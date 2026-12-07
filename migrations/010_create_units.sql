-- Structure only for now (used from a later session). Composite foreign keys on (property_id, x_id)
-- make it impossible at the database level to link rows from two different properties.
CREATE TABLE units (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  property_id INT UNSIGNED NOT NULL,
  room_type_id INT UNSIGNED NOT NULL,
  name VARCHAR(100) NOT NULL,
  status ENUM('active','maintenance','inactive') NOT NULL DEFAULT 'active',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_units_tenant_id (property_id, id),
  UNIQUE KEY uq_units_name (property_id, name),
  KEY idx_units_room_type (property_id, room_type_id),
  CONSTRAINT fk_units_property FOREIGN KEY (property_id) REFERENCES properties (id),
  CONSTRAINT fk_units_room_type FOREIGN KEY (property_id, room_type_id) REFERENCES room_types (property_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
