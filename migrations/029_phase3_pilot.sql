-- Phase 3: two-step sign-in, and a nightly picture of what is booked (booking pace can't be worked out afterwards).
ALTER TABLE users
  ADD COLUMN totp_secret VARCHAR(255) NULL,
  ADD COLUMN totp_enabled_at DATETIME NULL,
  ADD COLUMN totp_last_step BIGINT UNSIGNED NOT NULL DEFAULT 0;

CREATE TABLE user_recovery_codes (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  code_hash CHAR(64) NOT NULL,
  used_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_recovery_code (user_id, code_hash),
  CONSTRAINT fk_recovery_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per future night that has something booked, plus always one for the day itself, so a missed night can be told from an empty one.
CREATE TABLE booking_pace_daily (
  property_id INT UNSIGNED NOT NULL,
  taken_on DATE NOT NULL,
  stay_date DATE NOT NULL,
  units_available SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  nights_sold SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  ota_nights SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  room_revenue DECIMAL(12,2) NOT NULL DEFAULT 0,
  currency CHAR(3) NOT NULL,
  PRIMARY KEY (property_id, taken_on, stay_date),
  CONSTRAINT fk_pace_property FOREIGN KEY (property_id) REFERENCES properties (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
