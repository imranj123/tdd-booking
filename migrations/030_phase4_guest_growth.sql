-- Phase 4: guest records, automatic guest emails, enquiries and quotes, checkout recovery. Only adds tables and columns.
CREATE TABLE guests (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  property_id INT UNSIGNED NOT NULL,
  email VARCHAR(190) NOT NULL,
  name VARCHAR(150) NOT NULL,
  phone VARCHAR(40) NULL,
  country VARCHAR(80) NULL,
  unsub_token CHAR(48) NULL,
  unsubscribed_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_guests_email (property_id, email),
  UNIQUE KEY uq_guests_tenant (property_id, id),
  UNIQUE KEY uq_guests_unsub (unsub_token),
  KEY idx_guests_name (property_id, name),
  CONSTRAINT fk_guests_property FOREIGN KEY (property_id) REFERENCES properties (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE guest_notes (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  property_id INT UNSIGNED NOT NULL,
  guest_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NULL,
  body TEXT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_guest_notes (property_id, guest_id, created_at),
  CONSTRAINT fk_guest_notes_guest FOREIGN KEY (property_id, guest_id) REFERENCES guests (property_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE bookings
  ADD COLUMN guest_id INT UNSIGNED NULL,
  ADD COLUMN recovery_consent TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN recovery_sent_at DATETIME NULL,
  ADD KEY idx_bookings_guest (property_id, guest_id),
  ADD KEY idx_bookings_recovery (status, recovery_consent, recovery_sent_at);

-- Existing bookings: one guest per property and email. The latest details win later, as bookings come in.
INSERT INTO guests (property_id, email, name, phone, country, created_at, updated_at)
  SELECT property_id, LOWER(TRIM(guest_email)), MAX(guest_name), MAX(guest_phone), MAX(guest_country), MIN(created_at), NOW()
  FROM bookings WHERE guest_email LIKE '%_@_%' GROUP BY property_id, LOWER(TRIM(guest_email));
UPDATE bookings b JOIN guests g ON g.property_id = b.property_id AND g.email = LOWER(TRIM(b.guest_email)) SET b.guest_id = g.id;

CREATE TABLE guest_message_settings (
  property_id INT UNSIGNED NOT NULL,
  kind VARCHAR(20) NOT NULL,
  is_enabled TINYINT(1) NOT NULL DEFAULT 0,
  days SMALLINT UNSIGNED NOT NULL,
  subject VARCHAR(200) NULL,
  body TEXT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (property_id, kind),
  CONSTRAINT fk_gms_property FOREIGN KEY (property_id) REFERENCES properties (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE guest_message_log (
  property_id INT UNSIGNED NOT NULL,
  booking_id INT UNSIGNED NOT NULL,
  kind VARCHAR(20) NOT NULL,
  email_log_id INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (property_id, booking_id, kind),
  CONSTRAINT fk_gml_booking FOREIGN KEY (property_id, booking_id) REFERENCES bookings (property_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE enquiries (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  property_id INT UNSIGNED NOT NULL,
  name VARCHAR(150) NOT NULL,
  email VARCHAR(190) NOT NULL,
  phone VARCHAR(40) NULL,
  check_in DATE NULL,
  check_out DATE NULL,
  adults TINYINT UNSIGNED NOT NULL DEFAULT 2,
  children TINYINT UNSIGNED NOT NULL DEFAULT 0,
  message TEXT NOT NULL,
  status ENUM('new','quoted','booked','closed') NOT NULL DEFAULT 'new',
  lang VARCHAR(5) NOT NULL DEFAULT 'en',
  ip_hash CHAR(64) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_enquiries_tenant (property_id, id),
  KEY idx_enquiries_list (property_id, status, created_at),
  KEY idx_enquiries_limit (property_id, ip_hash, created_at),
  CONSTRAINT fk_enquiries_property FOREIGN KEY (property_id) REFERENCES properties (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE quotes (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  property_id INT UNSIGNED NOT NULL,
  enquiry_id INT UNSIGNED NULL,
  token CHAR(48) NOT NULL,
  guest_name VARCHAR(150) NOT NULL,
  guest_email VARCHAR(190) NOT NULL,
  guest_phone VARCHAR(40) NULL,
  lang VARCHAR(5) NOT NULL DEFAULT 'en',
  check_in DATE NOT NULL,
  check_out DATE NOT NULL,
  adults TINYINT UNSIGNED NOT NULL,
  children TINYINT UNSIGNED NOT NULL DEFAULT 0,
  rooms JSON NOT NULL,
  total DECIMAL(12,2) NOT NULL,
  currency CHAR(3) NOT NULL,
  note TEXT NULL,
  expires_at DATETIME NOT NULL,
  status ENUM('sent','accepted','withdrawn') NOT NULL DEFAULT 'sent',
  booking_id INT UNSIGNED NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_quotes_token (token),
  UNIQUE KEY uq_quotes_tenant (property_id, id),
  KEY idx_quotes_enquiry (property_id, enquiry_id),
  CONSTRAINT fk_quotes_property FOREIGN KEY (property_id) REFERENCES properties (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
