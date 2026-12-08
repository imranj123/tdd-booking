-- Session 8: OTA calendar sync over iCal, one connection per unit and channel.

CREATE TABLE calendar_connections (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  property_id INT UNSIGNED NOT NULL,
  unit_id INT UNSIGNED NOT NULL,
  channel ENUM('booking_com','airbnb','agoda','expedia','vrbo','other') NOT NULL,
  name VARCHAR(100) NOT NULL,
  import_url TEXT NULL,
  export_token CHAR(48) NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  last_import_at DATETIME NULL,
  last_success_at DATETIME NULL,
  last_import_status ENUM('never','ok','error') NOT NULL DEFAULT 'never',
  last_error VARCHAR(255) NULL,
  fail_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  events_count INT UNSIGNED NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_calendar_connections_token (export_token),
  UNIQUE KEY uq_calendar_connections_pid (property_id, id),
  KEY idx_calendar_connections_unit (property_id, unit_id),
  CONSTRAINT fk_calendar_connections_property FOREIGN KEY (property_id) REFERENCES properties (id),
  CONSTRAINT fk_calendar_connections_unit FOREIGN KEY (property_id, unit_id) REFERENCES units (property_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE external_events (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  property_id INT UNSIGNED NOT NULL,
  connection_id INT UNSIGNED NOT NULL,
  unit_id INT UNSIGNED NOT NULL,
  uid VARCHAR(255) NOT NULL,
  start_date DATE NOT NULL,
  end_date DATE NOT NULL,
  summary VARCHAR(255) NULL,
  raw TEXT NULL,
  booking_id INT UNSIGNED NULL,
  last_seen_at DATETIME NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_external_events_uid (connection_id, uid),
  UNIQUE KEY uq_external_events_pid (property_id, id),
  KEY idx_external_events_unit (property_id, unit_id, start_date),
  CONSTRAINT fk_external_events_property FOREIGN KEY (property_id) REFERENCES properties (id),
  CONSTRAINT fk_external_events_connection FOREIGN KEY (property_id, connection_id) REFERENCES calendar_connections (property_id, id),
  CONSTRAINT fk_external_events_unit FOREIGN KEY (property_id, unit_id) REFERENCES units (property_id, id),
  CONSTRAINT fk_external_events_booking FOREIGN KEY (property_id, booking_id) REFERENCES bookings (property_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE ical_conflicts (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  property_id INT UNSIGNED NOT NULL,
  connection_id INT UNSIGNED NOT NULL,
  external_event_id INT UNSIGNED NOT NULL,
  unit_id INT UNSIGNED NOT NULL,
  booking_id INT UNSIGNED NULL,
  date_from DATE NOT NULL,
  date_to DATE NOT NULL,
  status ENUM('open','resolved') NOT NULL DEFAULT 'open',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  resolved_at DATETIME NULL,
  UNIQUE KEY uq_ical_conflicts_pair (property_id, external_event_id, booking_id),
  KEY idx_ical_conflicts_status (property_id, status),
  CONSTRAINT fk_ical_conflicts_property FOREIGN KEY (property_id) REFERENCES properties (id),
  CONSTRAINT fk_ical_conflicts_event FOREIGN KEY (property_id, external_event_id) REFERENCES external_events (property_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE availability_blocks
  MODIFY reason ENUM('owner_block','maintenance','booking_hold','booked','ota_block') NOT NULL,
  ADD COLUMN external_event_id INT UNSIGNED NULL AFTER booking_id,
  ADD KEY idx_availability_event (property_id, external_event_id);

ALTER TABLE bookings ADD COLUMN ota_channel VARCHAR(20) NULL AFTER source;

ALTER TABLE properties
  ADD COLUMN ical_export_other_channels TINYINT(1) NOT NULL DEFAULT 1,
  ADD COLUMN report_ota_blocks_occupied TINYINT(1) NOT NULL DEFAULT 1;

ALTER TABLE stats_daily ADD COLUMN ota_nights SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER nights_sold;
