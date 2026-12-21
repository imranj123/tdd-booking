-- Phase 8: bank transfer slips uploaded by guests. New table only.
CREATE TABLE payment_slips (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  property_id INT UNSIGNED NOT NULL,
  booking_id INT UNSIGNED NOT NULL,
  path VARCHAR(190) NOT NULL,
  mime VARCHAR(40) NOT NULL,
  size_bytes INT UNSIGNED NOT NULL,
  amount DECIMAL(12,2) NULL,
  note VARCHAR(255) NULL,
  status ENUM('new','accepted','rejected') NOT NULL DEFAULT 'new',
  reviewed_by INT UNSIGNED NULL,
  reviewed_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  UNIQUE KEY uq_slips_tenant_id (property_id, id),
  KEY idx_slips_booking (property_id, booking_id),
  CONSTRAINT fk_slips_booking FOREIGN KEY (property_id, booking_id) REFERENCES bookings (property_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
