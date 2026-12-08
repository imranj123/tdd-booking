-- Session 6: promo codes and automatic deals, child age bands, extra beds, season extra-guest rates, add-ons.

ALTER TABLE properties
  ADD COLUMN infant_max_age TINYINT UNSIGNED NOT NULL DEFAULT 5 AFTER report_exclude_owner_blocks,
  ADD COLUMN child_max_age TINYINT UNSIGNED NOT NULL DEFAULT 11 AFTER infant_max_age,
  ADD COLUMN infants_count_occupancy TINYINT(1) NOT NULL DEFAULT 0 AFTER child_max_age,
  ADD COLUMN allow_deal_stacking TINYINT(1) NOT NULL DEFAULT 0 AFTER infants_count_occupancy;

ALTER TABLE room_types
  ADD COLUMN extra_bed_max TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER extra_child_rate,
  ADD COLUMN extra_bed_rate DECIMAL(12,2) NULL AFTER extra_bed_max;

ALTER TABLE rate_seasons
  ADD COLUMN extra_adult_rate DECIMAL(12,2) NULL AFTER weekend_rate,
  ADD COLUMN extra_child_rate DECIMAL(12,2) NULL AFTER extra_adult_rate;

ALTER TABLE bookings
  ADD COLUMN infants SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER children,
  ADD COLUMN discount DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER subtotal,
  ADD COLUMN addons_total DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER discount,
  ADD COLUMN promo_code VARCHAR(40) NULL AFTER addons_total;

ALTER TABLE booking_rooms
  ADD COLUMN infants SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER children,
  ADD COLUMN extra_beds TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER infants;

-- kind 'code' needs a code; the others are automatic deals (threshold_days = days ahead / nights).
CREATE TABLE promotions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  property_id INT UNSIGNED NOT NULL,
  kind ENUM('code','early_bird','last_minute','long_stay') NOT NULL DEFAULT 'code',
  code VARCHAR(40) NULL,
  name VARCHAR(120) NOT NULL,
  discount_type ENUM('percent','fixed','free_nights') NOT NULL DEFAULT 'percent',
  value DECIMAL(12,2) NULL,
  stay_nights TINYINT UNSIGNED NULL,
  pay_nights TINYINT UNSIGNED NULL,
  room_type_ids JSON NULL,
  stay_from DATE NULL, stay_to DATE NULL,
  book_from DATE NULL, book_to DATE NULL,
  threshold_days SMALLINT UNSIGNED NULL,
  min_nights SMALLINT UNSIGNED NULL,
  min_value DECIMAL(12,2) NULL,
  max_uses INT UNSIGNED NULL,
  max_uses_per_email INT UNSIGNED NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_promotions_code (property_id, code),
  UNIQUE KEY uq_promotions_pid_id (property_id, id),
  CONSTRAINT fk_promotions_property FOREIGN KEY (property_id) REFERENCES properties (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per booking that got a discount. Only 'used' rows (confirmed bookings) count toward limits.
CREATE TABLE promotion_uses (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  property_id INT UNSIGNED NOT NULL,
  promotion_id INT UNSIGNED NOT NULL,
  booking_id INT UNSIGNED NOT NULL,
  email VARCHAR(190) NOT NULL,
  discount DECIMAL(12,2) NOT NULL,
  status ENUM('held','used','released') NOT NULL DEFAULT 'held',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_promotion_uses (booking_id, promotion_id),
  KEY idx_promotion_uses (property_id, promotion_id, status),
  CONSTRAINT fk_promotion_uses_promo FOREIGN KEY (property_id, promotion_id) REFERENCES promotions (property_id, id),
  CONSTRAINT fk_promotion_uses_booking FOREIGN KEY (property_id, booking_id) REFERENCES bookings (property_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE addons (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  property_id INT UNSIGNED NOT NULL,
  name VARCHAR(120) NOT NULL,
  description TEXT NULL,
  photo_path VARCHAR(255) NULL,
  price DECIMAL(12,2) NOT NULL,
  pricing_type ENUM('per_booking','per_night','per_guest','per_guest_night','per_item') NOT NULL DEFAULT 'per_booking',
  room_type_ids JSON NULL,
  available_from DATE NULL, available_to DATE NULL,
  max_quantity SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  info_fields JSON NULL,
  lead_hours SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  taxable TINYINT(1) NOT NULL DEFAULT 1,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  sort_order INT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_addons_pid_id (property_id, id),
  KEY idx_addons_property (property_id, is_active, sort_order),
  CONSTRAINT fk_addons_property FOREIGN KEY (property_id) REFERENCES properties (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Price snapshot per booking: later changes to the add-on never change this row.
CREATE TABLE booking_addons (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  property_id INT UNSIGNED NOT NULL,
  booking_id INT UNSIGNED NOT NULL,
  addon_id INT UNSIGNED NULL,
  name VARCHAR(120) NOT NULL,
  pricing_type VARCHAR(20) NOT NULL,
  unit_price DECIMAL(12,2) NOT NULL,
  quantity SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  total DECIMAL(12,2) NOT NULL,
  taxable TINYINT(1) NOT NULL DEFAULT 1,
  info JSON NULL,
  service_date DATE NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_booking_addons (property_id, booking_id),
  KEY idx_booking_addons_date (property_id, service_date),
  CONSTRAINT fk_booking_addons_booking FOREIGN KEY (property_id, booking_id) REFERENCES bookings (property_id, id) ON DELETE CASCADE,
  CONSTRAINT fk_booking_addons_addon FOREIGN KEY (property_id, addon_id) REFERENCES addons (property_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE bookings ADD COLUMN promotion_id INT UNSIGNED NULL AFTER promo_code;

-- Demo add-ons for the demo villa (code SHV).
INSERT INTO addons (property_id, name, description, price, pricing_type, max_quantity, info_fields, lead_hours, taxable, sort_order)
SELECT id, 'Airport pickup', 'Private car from Colombo airport (BIA) to the villa. Price per vehicle, up to 3 guests each.', 18000.00, 'per_item', 3,
       '["Flight number","Arrival time","Pickup location"]', 48, 1, 1 FROM properties WHERE code = 'SHV';
INSERT INTO addons (property_id, name, description, price, pricing_type, max_quantity, info_fields, lead_hours, taxable, sort_order)
SELECT id, 'Breakfast', 'Sri Lankan or continental breakfast on the terrace.', 2500.00, 'per_guest_night', 1, NULL, 0, 1, 2 FROM properties WHERE code = 'SHV';
INSERT INTO addons (property_id, name, description, price, pricing_type, max_quantity, info_fields, lead_hours, taxable, sort_order)
SELECT id, 'Ella Rock guided hike', 'Sunrise hike with a local guide, about 4 hours.', 6000.00, 'per_guest', 1, '["Preferred date"]', 24, 1, 3 FROM properties WHERE code = 'SHV';
INSERT INTO addons (property_id, name, description, price, pricing_type, max_quantity, info_fields, lead_hours, taxable, sort_order)
SELECT id, 'Ayurvedic massage', '60-minute full body massage at the villa.', 9500.00, 'per_item', 6, NULL, 24, 1, 4 FROM properties WHERE code = 'SHV';
INSERT INTO addons (property_id, name, description, price, pricing_type, max_quantity, info_fields, lead_hours, taxable, sort_order)
SELECT id, 'Late check-out', 'Keep your room until 4 pm (subject to availability).', 5000.00, 'per_booking', 1, NULL, 0, 1, 5 FROM properties WHERE code = 'SHV';
