-- Structure only for now (used from a later session). Composite foreign keys on (property_id, x_id)
-- make it impossible at the database level to link rows from two different properties.
-- UNIQUE (provider, provider_payment_id) stops a PayHere notification being recorded twice.
CREATE TABLE payments (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  property_id INT UNSIGNED NOT NULL,
  booking_id INT UNSIGNED NOT NULL,
  provider VARCHAR(20) NOT NULL DEFAULT 'payhere',
  provider_payment_id VARCHAR(100) NULL,
  amount DECIMAL(12,2) NOT NULL,
  currency CHAR(3) NOT NULL DEFAULT 'LKR',
  status ENUM('pending','success','failed','refunded') NOT NULL DEFAULT 'pending',
  raw_payload JSON NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_payments_provider_id (provider, provider_payment_id),
  KEY idx_payments_booking (property_id, booking_id),
  KEY idx_payments_created (property_id, created_at),
  CONSTRAINT fk_payments_property FOREIGN KEY (property_id) REFERENCES properties (id),
  CONSTRAINT fk_payments_booking FOREIGN KEY (property_id, booking_id) REFERENCES bookings (property_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
