-- Phase 8: gift vouchers sold by each property. New tables only.
CREATE TABLE gift_vouchers (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  property_id INT UNSIGNED NOT NULL,
  code VARCHAR(16) NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  balance DECIMAL(12,2) NOT NULL,
  currency CHAR(3) NOT NULL,
  buyer_name VARCHAR(150) NULL,
  buyer_email VARCHAR(190) NULL,
  recipient_name VARCHAR(150) NULL,
  recipient_email VARCHAR(190) NULL,
  message VARCHAR(500) NULL,
  paid_by VARCHAR(30) NOT NULL,
  status ENUM('active','cancelled') NOT NULL DEFAULT 'active',
  expires_on DATE NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_vouchers_tenant_id (property_id, id),
  UNIQUE KEY uq_vouchers_code (property_id, code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gift_voucher_uses (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  property_id INT UNSIGNED NOT NULL,
  voucher_id INT UNSIGNED NOT NULL,
  booking_id INT UNSIGNED NOT NULL,
  payment_id INT UNSIGNED NULL,
  amount DECIMAL(12,2) NOT NULL,
  used_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  KEY idx_voucher_uses (property_id, voucher_id),
  KEY idx_voucher_uses_booking (property_id, booking_id),
  CONSTRAINT fk_voucher_uses_voucher FOREIGN KEY (property_id, voucher_id) REFERENCES gift_vouchers (property_id, id),
  CONSTRAINT fk_voucher_uses_booking FOREIGN KEY (property_id, booking_id) REFERENCES bookings (property_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
