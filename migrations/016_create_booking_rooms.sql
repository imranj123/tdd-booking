-- Structure only for now (used from a later session). Composite foreign keys on (property_id, x_id)
-- make it impossible at the database level to link rows from two different properties.
-- unit_id can be NULL until a specific room is assigned. nightly_rates = {"2026-12-20": "23400.00", ...}
CREATE TABLE booking_rooms (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  property_id INT UNSIGNED NOT NULL,
  booking_id INT UNSIGNED NOT NULL,
  room_type_id INT UNSIGNED NOT NULL,
  unit_id INT UNSIGNED NULL,
  nightly_rates JSON NOT NULL,
  line_total DECIMAL(12,2) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_booking_rooms_booking (property_id, booking_id),
  CONSTRAINT fk_booking_rooms_property FOREIGN KEY (property_id) REFERENCES properties (id),
  CONSTRAINT fk_booking_rooms_booking FOREIGN KEY (property_id, booking_id) REFERENCES bookings (property_id, id),
  CONSTRAINT fk_booking_rooms_room_type FOREIGN KEY (property_id, room_type_id) REFERENCES room_types (property_id, id),
  CONSTRAINT fk_booking_rooms_unit FOREIGN KEY (property_id, unit_id) REFERENCES units (property_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
