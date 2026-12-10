-- chataiopensource migration: 20260929_vote_token.sql
--
-- See the PHP half (20260929_vote_token.php) for why voting needs a unique
-- per-attempt claim token.
--
-- The column *and* its index are both added by the PHP half: the runner applies
-- this file before the .php operations, so an index on votes(vote_token) here
-- would fail to parse on a database that does not have the column yet.
--
-- Apply with: php migrate.php

PRAGMA foreign_keys = ON;
