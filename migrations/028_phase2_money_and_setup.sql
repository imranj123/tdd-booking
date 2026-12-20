-- Phase 2: payment checks, commission disputes, part payments of statements, setup guide, demo property.
-- Only adds tables and columns; no data is removed.

-- One row per problem found in a property's payments. item_key names the problem, so checking again never adds it twice.
CREATE TABLE reconciliation_items (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  property_id INT UNSIGNED NOT NULL,
  booking_id INT UNSIGNED NOT NULL,
  payment_id INT UNSIGNED NULL,
  kind VARCHAR(30) NOT NULL,
  item_key VARCHAR(60) NOT NULL,
  amount DECIMAL(12,2) NOT NULL DEFAULT 0,
  currency CHAR(3) NOT NULL,
  detail VARCHAR(255) NOT NULL DEFAULT '',
  status ENUM('open','resolved') NOT NULL DEFAULT 'open',
  note VARCHAR(255) NULL,
  resolved_by INT UNSIGNED NULL,
  resolved_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_reconciliation_key (property_id, item_key),
  KEY idx_reconciliation_status (property_id, status, id),
  CONSTRAINT fk_reconciliation_booking FOREIGN KEY (property_id, booking_id) REFERENCES bookings (property_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- An owner questions one line of an issued statement. The statement itself never changes: an agreed credit becomes a line on the next one.
CREATE TABLE commission_disputes (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  property_id INT UNSIGNED NOT NULL,
  statement_id INT UNSIGNED NOT NULL,
  statement_line_id INT UNSIGNED NOT NULL,
  booking_id INT UNSIGNED NULL,
  status ENUM('open','accepted','rejected','withdrawn') NOT NULL DEFAULT 'open',
  reason VARCHAR(30) NOT NULL,
  line_amount DECIMAL(12,2) NOT NULL,
  credit_amount DECIMAL(12,2) NULL,
  currency CHAR(3) NOT NULL,
  opened_by INT UNSIGNED NULL,
  decided_by INT UNSIGNED NULL,
  decided_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_disputes_tenant_id (property_id, id),
  UNIQUE KEY uq_disputes_line (property_id, statement_line_id),
  KEY idx_disputes_status (status, id),
  KEY idx_disputes_statement (property_id, statement_id),
  CONSTRAINT fk_disputes_statement FOREIGN KEY (property_id, statement_id) REFERENCES statements (property_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE dispute_messages (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  property_id INT UNSIGNED NOT NULL,
  dispute_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NULL,
  from_admin TINYINT(1) NOT NULL DEFAULT 0,
  body TEXT NOT NULL,
  created_at DATETIME NOT NULL,
  KEY idx_dispute_messages (property_id, dispute_id, id),
  CONSTRAINT fk_dispute_messages_dispute FOREIGN KEY (property_id, dispute_id) REFERENCES commission_disputes (property_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE statement_lines
  MODIFY kind ENUM('booking','cancellation','manual','correction','dispute') NOT NULL,
  ADD COLUMN dispute_id INT UNSIGNED NULL AFTER booking_id;

-- What a property paid towards a statement. Several part payments can cover one.
CREATE TABLE statement_payments (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  property_id INT UNSIGNED NOT NULL,
  statement_id INT UNSIGNED NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  reference VARCHAR(100) NOT NULL,
  paid_on DATE NOT NULL,
  recorded_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  KEY idx_statement_payments (property_id, statement_id),
  CONSTRAINT fk_statement_payments_statement FOREIGN KEY (property_id, statement_id) REFERENCES statements (property_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT INTO statement_payments (property_id, statement_id, amount, reference, paid_on, created_at)
  SELECT property_id, id, total_due, COALESCE(payment_reference, ''), DATE(COALESCE(paid_at, updated_at)), NOW() FROM statements WHERE status = 'paid' AND total_due > 0;

ALTER TABLE statements ADD COLUMN reminders_sent TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER due_at;

-- Setup steps are worked out from the property's data. Only "not needed" answers are stored.
CREATE TABLE onboarding_progress (
  property_id INT UNSIGNED NOT NULL,
  step VARCHAR(30) NOT NULL,
  updated_by INT UNSIGNED NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (property_id, step),
  CONSTRAINT fk_onboarding_property FOREIGN KEY (property_id) REFERENCES properties (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE properties
  ADD COLUMN is_demo TINYINT(1) NOT NULL DEFAULT 0 AFTER status,
  ADD COLUMN golive_requested_at DATETIME NULL AFTER is_demo;
ALTER TABLE users ADD COLUMN is_demo TINYINT(1) NOT NULL DEFAULT 0 AFTER is_super_admin;
-- Made on the preview of a property that is not live yet: never billed, removed when it goes live.
ALTER TABLE bookings ADD COLUMN is_test TINYINT(1) NOT NULL DEFAULT 0 AFTER source;
