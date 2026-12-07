-- Structure only for now (used from a later session). Composite foreign keys on (property_id, x_id)
-- make it impossible at the database level to link rows from two different properties.
-- room_type_id NULL = applies to every room type of the property.
CREATE TABLE rate_seasons (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  property_id INT UNSIGNED NOT NULL,
  room_type_id INT UNSIGNED NULL,
  name VARCHAR(100) NOT NULL,
  start_date DATE NOT NULL,
  end_date DATE NOT NULL,
  nightly_rate DECIMAL(12,2) NOT NULL,
  min_nights INT NOT NULL DEFAULT 1,
  weekend_rate DECIMAL(12,2) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_rate_seasons_dates (property_id, start_date, end_date),
  KEY idx_rate_seasons_room_type (property_id, room_type_id),
  CONSTRAINT fk_rate_seasons_property FOREIGN KEY (property_id) REFERENCES properties (id),
  CONSTRAINT fk_rate_seasons_room_type FOREIGN KEY (property_id, room_type_id) REFERENCES room_types (property_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
