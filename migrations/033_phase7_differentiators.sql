-- Phase 7: upselling after booking, channel manager groundwork, online check-in (names and arrival time only).
-- Only adds tables and columns.
ALTER TABLE addons
  ADD COLUMN offer_after_booking TINYINT(1) NOT NULL DEFAULT 0 AFTER is_active,
  ADD COLUMN min_nights SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER lead_hours;

CREATE TABLE addon_orders (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  property_id INT UNSIGNED NOT NULL,
  booking_id INT UNSIGNED NOT NULL,
  addon_id INT UNSIGNED NOT NULL,
  quantity SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  info JSON NULL,
  total DECIMAL(12,2) NOT NULL,
  status ENUM('requested','accepted','declined') NOT NULL DEFAULT 'requested',
  booking_addon_id INT UNSIGNED NULL,
  decided_by INT UNSIGNED NULL,
  decided_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_addon_orders_tenant (property_id, id),
  KEY idx_addon_orders_booking (property_id, booking_id, status),
  KEY idx_addon_orders_addon (property_id, addon_id),
  CONSTRAINT fk_addon_orders_booking FOREIGN KEY (property_id, booking_id) REFERENCES bookings (property_id, id) ON DELETE CASCADE,
  CONSTRAINT fk_addon_orders_addon FOREIGN KEY (property_id, addon_id) REFERENCES addons (property_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE bookings
  ADD COLUMN external_provider VARCHAR(30) NULL,
  ADD COLUMN external_booking_id VARCHAR(100) NULL,
  ADD UNIQUE KEY uq_bookings_external (property_id, external_provider, external_booking_id);

CREATE TABLE channel_mappings (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  property_id INT UNSIGNED NOT NULL,
  provider VARCHAR(30) NOT NULL,
  room_type_id INT UNSIGNED NOT NULL,
  external_room_id VARCHAR(100) NOT NULL,
  external_rate_id VARCHAR(100) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_channel_map (property_id, provider, room_type_id),
  CONSTRAINT fk_channel_map_room FOREIGN KEY (property_id, room_type_id) REFERENCES room_types (property_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE channel_outbox (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  property_id INT UNSIGNED NOT NULL,
  provider VARCHAR(30) NOT NULL,
  kind ENUM('availability','rates') NOT NULL,
  room_type_id INT UNSIGNED NOT NULL,
  date_from DATE NOT NULL,
  date_to DATE NOT NULL,
  status ENUM('pending','sent','failed','skipped') NOT NULL DEFAULT 'pending',
  attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  last_error VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_outbox_pending (property_id, provider, kind, room_type_id, status),
  KEY idx_outbox_age (status, updated_at),
  CONSTRAINT fk_outbox_room FOREIGN KEY (property_id, room_type_id) REFERENCES room_types (property_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE guest_registrations (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  property_id INT UNSIGNED NOT NULL,
  booking_id INT UNSIGNED NOT NULL,
  arrival_time TIME NOT NULL,
  note VARCHAR(500) NULL,
  submitted_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_registration_booking (property_id, booking_id),
  UNIQUE KEY uq_registration_tenant (property_id, id),
  CONSTRAINT fk_registration_booking FOREIGN KEY (property_id, booking_id) REFERENCES bookings (property_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE registration_guests (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  property_id INT UNSIGNED NOT NULL,
  registration_id INT UNSIGNED NOT NULL,
  full_name VARCHAR(120) NOT NULL,
  is_child TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_registration_guests (property_id, registration_id),
  CONSTRAINT fk_registration_guests FOREIGN KEY (property_id, registration_id) REFERENCES guest_registrations (property_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
