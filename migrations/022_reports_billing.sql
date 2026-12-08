-- Session 5: reporting cache and TDD billing statements.

ALTER TABLE properties
  ADD COLUMN report_noshow_revenue ENUM('paid','total','none') NOT NULL DEFAULT 'paid' AFTER guest_cancel_days,
  ADD COLUMN report_exclude_owner_blocks TINYINT(1) NOT NULL DEFAULT 0 AFTER report_noshow_revenue;

ALTER TABLE plans
  ADD COLUMN commission_base ENUM('excl_tax','incl_tax') NOT NULL DEFAULT 'excl_tax' AFTER commission_percent,
  ADD COLUMN commission_sources VARCHAR(50) NOT NULL DEFAULT 'website,manual' AFTER commission_base;

-- One row per property, night and room type. Rebuilt nightly and whenever a booking or block changes.
CREATE TABLE stats_daily (
  property_id INT UNSIGNED NOT NULL,
  date DATE NOT NULL,
  room_type_id INT UNSIGNED NOT NULL,
  units_available SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  nights_sold SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  room_revenue DECIMAL(12,2) NOT NULL DEFAULT 0,
  bookings_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (property_id, date, room_type_id),
  CONSTRAINT fk_stats_daily_property FOREIGN KEY (property_id) REFERENCES properties (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE statements (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  property_id INT UNSIGNED NOT NULL,
  period_month CHAR(7) NOT NULL,
  number VARCHAR(20) NULL,
  plan_snapshot JSON NULL,
  monthly_fee DECIMAL(12,2) NOT NULL DEFAULT 0,
  commission_base DECIMAL(12,2) NOT NULL DEFAULT 0,
  commission_rate DECIMAL(5,2) NULL,
  commission_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
  adjustments DECIMAL(12,2) NOT NULL DEFAULT 0,
  total_due DECIMAL(12,2) NOT NULL DEFAULT 0,
  currency CHAR(3) NOT NULL DEFAULT 'LKR',
  status ENUM('draft','issued','paid','void') NOT NULL DEFAULT 'draft',
  issued_at DATETIME NULL,
  due_at DATETIME NULL,
  paid_at DATETIME NULL,
  payment_reference VARCHAR(100) NULL,
  notes TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_statements_period (property_id, period_month),
  UNIQUE KEY uq_statements_number (number),
  UNIQUE KEY uq_statements_pid_id (property_id, id),
  KEY idx_statements_status (status, issued_at),
  CONSTRAINT fk_statements_property FOREIGN KEY (property_id) REFERENCES properties (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- kind: booking (commission on one booking), cancellation (credit for a booking billed earlier), manual (admin adjustment).
CREATE TABLE statement_lines (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  property_id INT UNSIGNED NOT NULL,
  statement_id INT UNSIGNED NOT NULL,
  kind ENUM('booking','cancellation','manual') NOT NULL,
  booking_id INT UNSIGNED NULL,
  reference VARCHAR(30) NULL,
  description VARCHAR(255) NOT NULL,
  base DECIMAL(12,2) NOT NULL DEFAULT 0,
  rate DECIMAL(5,2) NULL,
  amount DECIMAL(12,2) NOT NULL DEFAULT 0,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_statement_lines (property_id, statement_id),
  KEY idx_statement_lines_booking (booking_id, kind),
  CONSTRAINT fk_statement_lines_statement FOREIGN KEY (property_id, statement_id) REFERENCES statements (property_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE platform_settings (
  name VARCHAR(60) PRIMARY KEY,
  value VARCHAR(255) NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT INTO platform_settings (name, value) VALUES ('suspend_overdue_booking_pages', '0');

-- Existing confirmed bookings get the plan rate now (Session 4 set it at hold time; from now on it is set at confirmation).
UPDATE bookings b JOIN properties p ON p.id = b.property_id JOIN plans pl ON pl.id = p.plan_id
  SET b.commission_rate_snapshot = pl.commission_percent
  WHERE b.commission_rate_snapshot IS NULL AND b.status IN ('confirmed','checked_in','checked_out');

ALTER TABLE email_log ADD COLUMN attach_statement_id INT UNSIGNED NULL AFTER attach_voucher;
