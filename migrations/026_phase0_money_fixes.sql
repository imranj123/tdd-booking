-- Phase 0: statements in the property's currency, replaceable voids, late/changed bookings, refunds, payment recovery,
-- approval deadlines and hold limits. Only adds columns and indexes; no data is removed.

-- A voided statement no longer blocks its month: void_seq is 0 for the live statement and the row's own id once voided.
ALTER TABLE statements
  ADD COLUMN void_seq INT UNSIGNED NOT NULL DEFAULT 0 AFTER period_month,
  ADD COLUMN fee_fx_rate DECIMAL(18,8) NULL AFTER monthly_fee;
UPDATE statements SET void_seq = id WHERE status = 'void';
ALTER TABLE statements
  ADD UNIQUE KEY uq_statements_live (property_id, period_month, void_seq),
  DROP INDEX uq_statements_period;

-- correction: the booking changed after it was billed. src_base = base in the booking's own currency, fx_rate = booking → statement currency (NULL = same).
ALTER TABLE statement_lines
  MODIFY kind ENUM('booking','cancellation','manual','correction') NOT NULL,
  ADD COLUMN src_base DECIMAL(12,2) NULL AFTER base,
  ADD COLUMN fx_rate DECIMAL(18,8) NULL AFTER src_base;
UPDATE statement_lines SET src_base = base WHERE booking_id IS NOT NULL;

-- Commission is for website bookings by default, and never for OTA bookings.
ALTER TABLE plans MODIFY commission_sources VARCHAR(50) NOT NULL DEFAULT 'website';
UPDATE plans SET commission_sources = 'website';

-- refund_of_id: the payment a 'refunded' row gives back. applied = 0: verified money that has not reached its booking yet (retried by cron).
ALTER TABLE payments
  ADD COLUMN refund_of_id INT UNSIGNED NULL AFTER booking_id,
  ADD COLUMN applied TINYINT(1) NOT NULL DEFAULT 1 AFTER status,
  ADD UNIQUE KEY uq_payments_tenant_id (property_id, id),
  ADD KEY idx_payments_refund_of (property_id, refund_of_id),
  ADD KEY idx_payments_applied (applied, updated_at);
ALTER TABLE payments
  ADD CONSTRAINT fk_payments_refund_of FOREIGN KEY (property_id, refund_of_id) REFERENCES payments (property_id, id);

-- Requests waiting for approval end by themselves. hold_ip is a keyed hash (never the address), cleared after 7 days.
ALTER TABLE properties ADD COLUMN approval_hours SMALLINT UNSIGNED NULL DEFAULT 24 AFTER auto_confirm_pay_at_property;
ALTER TABLE bookings
  ADD COLUMN approval_expires_at DATETIME NULL AFTER awaiting_approval,
  ADD COLUMN approval_remind_at DATETIME NULL AFTER approval_expires_at,
  ADD COLUMN hold_ip CHAR(32) NULL,
  ADD KEY idx_bookings_approval (awaiting_approval, approval_expires_at),
  ADD KEY idx_bookings_hold_ip (hold_ip, created_at);
UPDATE bookings SET approval_expires_at = DATE_ADD(NOW(), INTERVAL 24 HOUR) WHERE status = 'pending' AND awaiting_approval = 1;
