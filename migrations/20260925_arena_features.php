<?php
declare(strict_types=1);

/**
 * PHP half of migrations/20260925_arena_features.sql.
 *
 * That .sql is a one-shot upgrade for databases created by the *previous*
 * schema.sql, and its own header says so: the ALTER TABLE statements fail with
 * "duplicate column name" on a fresh install, because the current schema.sql
 * already declares every column it tries to add.
 *
 * This gives the runner the three-way answer it needs, by counting how many of
 * the arena columns are already present:
 *
 *   all present  - fully up to date. Skip. The normal case: a fresh install from
 *                  schema.sql, or a database migrated earlier.
 *   none present - a genuine pre-arena database. Run the .sql as written; it
 *                  creates the tables and does the backfill in one transaction.
 *   some present - somebody ran the .sql by hand and it stopped part way. The
 *                  .sql cannot be re-run (its first ALTER would fail), but its
 *                  CREATE TABLE statements are the *first* thing it does, so the
 *                  tables are already there and only the columns, indexes and
 *                  backfill are outstanding. Those are reproduced below as
 *                  introspective steps that add just what is missing.
 *
 * A partly-upgraded database must be repaired rather than skipped: skipping it
 * would leave the app silently broken, which is much worse than a loud failure.
 */

// Local variables rather than constants: this file is `require`d, not
// `require_once`d, so a second run in the same process would redeclare.
$voteColumns = [
    'category', 'both_bad', 'turns', 'temperature', 'max_tokens', 'client_ip', 'voted_at',
];
$modelColumns = ['org', 'license', 'params', 'context_length', 'release_date'];

/** @return int How many of the arena columns `votes` already has. */
$countPresent = static function (object $pdo) use ($voteColumns): int {
    $votes = migrate_columns($pdo, 'votes');
    if ($votes === []) {
        // No votes table at all: not this migration's business. Report "fully
        // up to date" so the runner stands down rather than failing on ALTERs
        // against a table that is not there.
        return count($voteColumns);
    }
    return count(array_intersect($voteColumns, $votes));
};

return [
    // Apply unless every column is already there.
    'when' => static fn (object $pdo): bool => $countPresent($pdo) < count($voteColumns),

    // Run the one-shot DDL only when none of it is in place yet.
    'sql' => static fn (object $pdo): bool => $countPresent($pdo) === 0,

    'steps' => [
        [
            'add_column' => [
                'votes' => [
                    'category'    => "TEXT NOT NULL DEFAULT 'overall'",
                    'both_bad'    => 'INTEGER NOT NULL DEFAULT 0',
                    'turns'       => 'INTEGER NOT NULL DEFAULT 1',
                    'temperature' => 'REAL',
                    'max_tokens'  => 'INTEGER',
                    'client_ip'   => 'TEXT',
                    'voted_at'    => 'DATETIME',
                ],
                'models' => [
                    'org'            => 'TEXT',
                    'license'        => 'TEXT',
                    'params'         => 'TEXT',
                    'context_length' => 'INTEGER',
                    'release_date'   => 'TEXT',
                ],
            ],
        ],
        [
            // Backfill and indexes, mirroring the tail of the .sql. Every
            // statement is idempotent, so re-running is harmless.
            'sql' => "UPDATE votes SET category = 'overall' WHERE category IS NULL OR category = '';
UPDATE votes SET both_bad = 0 WHERE both_bad IS NULL;
UPDATE votes SET turns = 1 WHERE turns IS NULL OR turns < 1;
CREATE INDEX IF NOT EXISTS idx_votes_battle_cat ON votes(category);
CREATE INDEX IF NOT EXISTS idx_turns_battle ON battle_turns(battle_id, turn_index);
CREATE INDEX IF NOT EXISTS idx_models_provider ON models(provider);",
        ],
    ],
];
