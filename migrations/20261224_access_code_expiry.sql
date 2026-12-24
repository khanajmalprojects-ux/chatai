-- Time-limited access codes: add expires_at so paid passes can expire.
-- SQLite has no ALTER TABLE ... ADD COLUMN IF NOT EXISTS, so the column is
-- added by 20261224_access_code_expiry.php. This half is a no-op.

SELECT 1;
