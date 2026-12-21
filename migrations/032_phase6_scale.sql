-- Phase 6: website funnel counts and property groups. Only adds tables and one column.
CREATE TABLE funnel_daily (
  property_id INT UNSIGNED NOT NULL,
  day DATE NOT NULL,
  searches INT UNSIGNED NOT NULL DEFAULT 0,
  results INT UNSIGNED NOT NULL DEFAULT 0,
  details INT UNSIGNED NOT NULL DEFAULT 0,
  holds INT UNSIGNED NOT NULL DEFAULT 0,
  bookings INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (property_id, day),
  CONSTRAINT fk_funnel_property FOREIGN KEY (property_id) REFERENCES properties (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE organisations (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(150) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_organisations_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE properties ADD COLUMN organisation_id INT UNSIGNED NULL, ADD KEY idx_properties_org (organisation_id),
  ADD CONSTRAINT fk_properties_org FOREIGN KEY (organisation_id) REFERENCES organisations (id) ON DELETE SET NULL;
