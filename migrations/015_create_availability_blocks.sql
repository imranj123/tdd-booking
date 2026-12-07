-- Structure only for now (used from a later session). Composite foreign keys on (property_id, x_id)
-- make it impossible at the database level to link rows from two different properties.
-- UNIQUE (unit_id, date) is what makes double bookings impossible: one row per unit per night.
CREATE TABLE availability_blocks (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  property_id INT UNSIGNED NOT NULL,
  unit_id INT UNSIGNED NOT NULL,
  date DATE NOT NULL,
  reason ENUM('owner_block','maintenance','booking_hold','booked') NOT NULL,
  booking_id INT UNSIGNED NULL,
  hold_expires_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_availability_unit_date (unit_id, date),
  KEY idx_availability_date (property_id, date),
  KEY idx_availability_booking (property_id, booking_id),
  KEY idx_availability_hold (hold_expires_at),
  CONSTRAINT fk_availability_property FOREIGN KEY (property_id) REFERENCES properties (id),
  CONSTRAINT fk_availability_unit FOREIGN KEY (property_id, unit_id) REFERENCES units (property_id, id),
  CONSTRAINT fk_availability_booking FOREIGN KEY (property_id, booking_id) REFERENCES bookings (property_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
