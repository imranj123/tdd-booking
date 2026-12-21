-- Phase 8: review requests. Only adds columns.
ALTER TABLE properties ADD COLUMN review_url VARCHAR(255) NULL;
ALTER TABLE bookings ADD COLUMN review_clicked_at DATETIME NULL;
