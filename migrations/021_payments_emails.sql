-- Session 4: checkout, payments, emails, bookings screen.
ALTER TABLE bookings
  MODIFY status ENUM('pending','confirmed','cancelled','checked_in','checked_out','no_show','expired','payment_conflict') NOT NULL DEFAULT 'pending',
  MODIFY payment_status ENUM('unpaid','deposit_paid','paid','refunded') NOT NULL DEFAULT 'unpaid',
  ADD COLUMN payment_method VARCHAR(30) NULL AFTER payment_status,
  ADD COLUMN awaiting_approval TINYINT(1) NOT NULL DEFAULT 0 AFTER payment_method,
  ADD COLUMN confirmed_at DATETIME NULL AFTER terms_accepted_at,
  ADD COLUMN checked_in_at DATETIME NULL AFTER confirmed_at,
  ADD COLUMN checked_out_at DATETIME NULL AFTER checked_in_at,
  ADD COLUMN cancel_reason VARCHAR(255) NULL AFTER cancelled_at,
  ADD COLUMN cancelled_by ENUM('guest','property','system') NULL AFTER cancel_reason,
  ADD COLUMN override_reason VARCHAR(255) NULL AFTER price_breakdown,
  ADD KEY idx_bookings_check_out (property_id, check_out);

ALTER TABLE payments
  MODIFY provider VARCHAR(30) NOT NULL DEFAULT 'payhere',
  MODIFY status ENUM('pending','success','failed','cancelled','chargedback','refunded','rejected') NOT NULL DEFAULT 'pending',
  ADD COLUMN method VARCHAR(30) NULL AFTER status,
  ADD COLUMN note VARCHAR(255) NULL AFTER method,
  ADD COLUMN recorded_by INT UNSIGNED NULL AFTER note,
  ADD COLUMN updated_at DATETIME NULL AFTER created_at;

-- auto_confirm_pay_at_property: confirm "pay at property" bookings straight away (default: owner approves).
-- guest_cancel_days: guests may cancel online until this many days before check-in (NULL = not online).
ALTER TABLE properties
  ADD COLUMN auto_confirm_pay_at_property TINYINT(1) NOT NULL DEFAULT 0 AFTER deposit_percent,
  ADD COLUMN guest_cancel_days SMALLINT UNSIGNED NULL DEFAULT 1 AFTER auto_confirm_pay_at_property;

CREATE TABLE email_log (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  property_id INT UNSIGNED NULL,
  booking_id INT UNSIGNED NULL,
  to_email VARCHAR(190) NOT NULL,
  template VARCHAR(50) NOT NULL,
  subject VARCHAR(255) NOT NULL,
  html MEDIUMTEXT NOT NULL,
  reply_to VARCHAR(190) NULL,
  from_name VARCHAR(150) NULL,
  attach_voucher TINYINT(1) NOT NULL DEFAULT 0,
  status ENUM('queued','sent','failed') NOT NULL DEFAULT 'queued',
  attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  error VARCHAR(500) NULL,
  next_attempt_at DATETIME NULL,
  sent_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_email_queue (status, next_attempt_at),
  KEY idx_email_booking (property_id, booking_id),
  CONSTRAINT fk_email_property FOREIGN KEY (property_id) REFERENCES properties (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE booking_notes (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  property_id INT UNSIGNED NOT NULL,
  booking_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NULL,
  body TEXT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_booking_notes (property_id, booking_id),
  CONSTRAINT fk_booking_notes_property FOREIGN KEY (property_id) REFERENCES properties (id),
  CONSTRAINT fk_booking_notes_booking FOREIGN KEY (property_id, booking_id) REFERENCES bookings (property_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
