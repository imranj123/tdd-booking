-- Phase 8: "Best price here" badge and direct booking perks. Only adds columns.
ALTER TABLE properties ADD COLUMN direct_badge VARCHAR(60) NULL;
ALTER TABLE properties ADD COLUMN direct_perks TEXT NULL;
