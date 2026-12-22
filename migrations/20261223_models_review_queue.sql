-- chataiopensource migration: 20261223_models_review_queue.sql
--
-- Adds the models_review_queue table for the sync_models cron job.
--
-- Provider-sourced model candidates land here for human review before being
-- published to the models table. Nothing auto-publishes: a human must
-- explicitly approve each row.
--
-- Apply with: php migrate.php
-- Idempotent: CREATE TABLE IF NOT EXISTS.

PRAGMA foreign_keys = ON;
