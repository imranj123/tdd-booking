-- Phase 5: booking changes, housekeeping, support tickets. Only adds tables, columns and one role value.
CREATE TABLE booking_change_requests (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  property_id INT UNSIGNED NOT NULL,
  booking_id INT UNSIGNED NOT NULL,
  check_in DATE NOT NULL,
  check_out DATE NOT NULL,
  adults TINYINT UNSIGNED NOT NULL,
  children TINYINT UNSIGNED NOT NULL DEFAULT 0,
  message TEXT NULL,
  quoted_total DECIMAL(12,2) NOT NULL,
  status ENUM('pending','approved','declined','withdrawn') NOT NULL DEFAULT 'pending',
  decided_by INT UNSIGNED NULL,
  decided_at DATETIME NULL,
  decline_reason VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_bcr_tenant (property_id, id),
  KEY idx_bcr_booking (property_id, booking_id, status),
  CONSTRAINT fk_bcr_booking FOREIGN KEY (property_id, booking_id) REFERENCES bookings (property_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE booking_revisions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  property_id INT UNSIGNED NOT NULL,
  booking_id INT UNSIGNED NOT NULL,
  source ENUM('staff','guest') NOT NULL,
  request_id INT UNSIGNED NULL,
  changed_by INT UNSIGNED NULL,
  before_json JSON NOT NULL,
  after_json JSON NOT NULL,
  old_total DECIMAL(12,2) NOT NULL,
  new_total DECIMAL(12,2) NOT NULL,
  reason VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_revisions_booking (property_id, booking_id, id),
  CONSTRAINT fk_revisions_booking FOREIGN KEY (property_id, booking_id) REFERENCES bookings (property_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE property_users MODIFY role ENUM('owner','manager','front_desk','housekeeping') NOT NULL;

ALTER TABLE units
  ADD COLUMN cleaning_status ENUM('clean','dirty','inspect') NOT NULL DEFAULT 'clean',
  ADD COLUMN cleaning_updated_at DATETIME NULL;

CREATE TABLE housekeeping_tasks (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  property_id INT UNSIGNED NOT NULL,
  unit_id INT UNSIGNED NOT NULL,
  booking_id INT UNSIGNED NULL,
  kind ENUM('turnover','clean','inspect','other') NOT NULL,
  due_date DATE NOT NULL,
  assigned_to INT UNSIGNED NULL,
  note VARCHAR(500) NULL,
  status ENUM('open','done','cancelled') NOT NULL DEFAULT 'open',
  done_at DATETIME NULL,
  done_by INT UNSIGNED NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_hk_booking (property_id, booking_id, unit_id, kind),
  KEY idx_hk_day (property_id, status, due_date),
  CONSTRAINT fk_hk_property FOREIGN KEY (property_id) REFERENCES properties (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE maintenance_issues (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  property_id INT UNSIGNED NOT NULL,
  unit_id INT UNSIGNED NULL,
  title VARCHAR(150) NOT NULL,
  details TEXT NULL,
  priority ENUM('low','normal','urgent') NOT NULL DEFAULT 'normal',
  status ENUM('open','in_progress','resolved') NOT NULL DEFAULT 'open',
  reported_by INT UNSIGNED NULL,
  assigned_to INT UNSIGNED NULL,
  block_from DATE NULL,
  block_to DATE NULL,
  resolved_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_issues (property_id, status, priority),
  CONSTRAINT fk_issues_property FOREIGN KEY (property_id) REFERENCES properties (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE support_tickets (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  property_id INT UNSIGNED NOT NULL,
  opened_by INT UNSIGNED NULL,
  subject VARCHAR(150) NOT NULL,
  status ENUM('open','answered','closed') NOT NULL DEFAULT 'open',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_message_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_tickets_tenant (property_id, id),
  KEY idx_tickets_status (status, last_message_at),
  CONSTRAINT fk_tickets_property FOREIGN KEY (property_id) REFERENCES properties (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE support_messages (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  property_id INT UNSIGNED NOT NULL,
  ticket_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NULL,
  from_staff TINYINT(1) NOT NULL DEFAULT 0,
  internal TINYINT(1) NOT NULL DEFAULT 0,
  body TEXT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_support_messages (property_id, ticket_id, id),
  CONSTRAINT fk_support_messages_ticket FOREIGN KEY (property_id, ticket_id) REFERENCES support_tickets (property_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
