-- chataiopensource migration: 20260930_model_min_tokens.sql
--
-- Per-model minimum output budget (diffusion/reasoning models return empty
-- responses when the request budget is too small to finish).
-- No pure-SQL steps needed: the column is added by the .php half. This file
-- exists so the migration runner sees a complete pair.
--
-- Apply with: php migrate.php

PRAGMA foreign_keys = ON;
