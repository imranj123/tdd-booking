-- Structure only for now (used from a later session). Composite foreign keys on (property_id, x_id)
-- make it impossible at the database level to link rows from two different properties.
CREATE TABLE room_types (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  property_id INT UNSIGNED NOT NULL,
  name VARCHAR(120) NOT NULL,
  slug VARCHAR(80) NOT NULL,
  description TEXT NULL,
  max_adults SMALLINT UNSIGNED NOT NULL DEFAULT 2,
  max_children SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  max_occupancy SMALLINT UNSIGNED NOT NULL DEFAULT 2,
  bed_config VARCHAR(150) NULL,
  size_sqm DECIMAL(7,2) NULL,
  base_rate DECIMAL(12,2) NOT NULL DEFAULT 0,
  extra_adult_rate DECIMAL(12,2) NULL,
  extra_child_rate DECIMAL(12,2) NULL,
  sort_order INT NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_room_types_tenant_id (property_id, id),
  UNIQUE KEY uq_room_types_slug (property_id, slug),
  CONSTRAINT fk_room_types_property FOREIGN KEY (property_id) REFERENCES properties (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
