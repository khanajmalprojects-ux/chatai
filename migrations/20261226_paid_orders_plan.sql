-- Paid orders record the plan they were sold for ('lifetime' or 'monthly').
-- schema.sql already has the column on fresh installs; the PHP half adds it
-- to existing databases idempotently.
SELECT 1;
