-- Add affiliate_url and sponsored columns to the models table.
-- affiliate_url: outbound link (e.g. provider affiliate) shown on model detail pages.
-- sponsored: boolean flag for sponsored/featured model placement in pools and leaderboards.
ALTER TABLE models ADD COLUMN affiliate_url TEXT;
ALTER TABLE models ADD COLUMN sponsored INTEGER NOT NULL DEFAULT 0;
CREATE INDEX IF NOT EXISTS idx_models_sponsored ON models(sponsored);
