-- Phase 8: opt-in for the Google hotel list feed. Only adds a column.
ALTER TABLE properties ADD COLUMN google_listing TINYINT(1) NOT NULL DEFAULT 0;
