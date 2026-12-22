-- chataiopensource migration: 20261223_vote_integrity.sql
--
-- Adds the vote_integrity table for per-IP vote caps and repeat-pair throttling.
--
-- ip_hash is sha256(client_ip + server_salt), so no raw IP is stored.
-- vote_count is the number of votes cast today (UTC day).
-- vote_date is the UTC day (Y-m-d) the counter belongs to.
-- last_pair is "modelA:modelB" for the repeat-pair throttle.
-- last_pair_ts is the unix timestamp of the last vote on that pair.
--
-- Apply with: php migrate.php
-- Idempotent: the .php half creates the table only if it does not exist.

PRAGMA foreign_keys = ON;
