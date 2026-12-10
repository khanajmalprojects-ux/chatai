<?php
declare(strict_types=1);

/**
 * Adds votes.vote_token, the claim token that makes voting atomic.
 *
 * Why a token and not just a guarded UPDATE: the guarded UPDATE
 *
 *     UPDATE votes SET winner_id = ... WHERE id = ? AND voted_at IS NULL
 *
 * is atomic, but on the sqlite3-CLI fallback the statement is buffered until
 * commit(), so neither rowCount() nor a SELECT inside the same transaction can
 * tell us whether *our* UPDATE matched a row or a concurrent vote got there
 * first. SQLite's CURRENT_TIMESTAMP only has one-second resolution, so reading
 * voted_at back cannot disambiguate two votes in the same second either.
 *
 * Writing a per-request random token into the same UPDATE that claims the row
 * gives a value that is unique to this attempt. After commit, re-reading the
 * row answers the question exactly: our token means we won, a different
 * non-null token means we lost the race (409), and NULL means the write never
 * landed at all.
 */
return [
    [
        'add_column' => [
            'votes' => [
                'vote_token' => 'TEXT',
            ],
        ],
    ],
    [
        // Runs after the column exists. The runner applies the .sql half before
        // any of these steps, so the index cannot live there.
        //
        // A token is only ever compared by primary-key lookup on the battle id,
        // so an index on the token itself is not on the hot path. This one is
        // for audit/repair tooling ("which battles were claimed?").
        'sql' => 'CREATE INDEX IF NOT EXISTS idx_votes_token ON votes(vote_token);',
    ],
];
