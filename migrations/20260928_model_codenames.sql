-- chataiopensource migration: 20260928_model_codenames.sql
--
-- Model display type (chat / router / image / video) and pre-release codename
-- support (LMArena parity: unreleased models battle under a codename).
-- No pure-SQL steps needed: columns are added by the .php half. This file
-- exists so the migration runner sees a complete pair.
--
-- Apply with: php migrate.php

PRAGMA foreign_keys = ON;
