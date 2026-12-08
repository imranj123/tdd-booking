-- Session 3: guest booking, holds and references.
-- properties.code: 3–4 uppercase letters used in booking references (SHV-2612-K7QM).
ALTER TABLE properties ADD COLUMN code VARCHAR(4) NULL AFTER slug, ADD UNIQUE KEY uq_properties_code (code);
UPDATE properties SET code = 'SHV' WHERE slug = 'serendib-hills';

-- base_occupancy: guests included in the rate; extra adult/child charges apply above it.
-- includes_all_rooms: booking this room type takes the whole property (e.g. Entire Villa).
ALTER TABLE room_types
  ADD COLUMN base_occupancy SMALLINT UNSIGNED NOT NULL DEFAULT 2 AFTER max_occupancy,
  ADD COLUMN includes_all_rooms TINYINT(1) NOT NULL DEFAULT 0 AFTER extra_child_rate;
UPDATE room_types rt JOIN properties p ON p.id = rt.property_id SET rt.includes_all_rooms = 1, rt.base_occupancy = 6
  WHERE p.slug = 'serendib-hills' AND rt.slug = 'entire-villa';

ALTER TABLE bookings
  MODIFY status ENUM('pending','confirmed','cancelled','checked_in','checked_out','no_show','expired') NOT NULL DEFAULT 'pending',
  ADD COLUMN manage_token CHAR(48) NULL AFTER reference,
  ADD COLUMN service_charge DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER subtotal,
  ADD COLUMN vat DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER service_charge,
  ADD COLUMN balance_due DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER deposit_due,
  ADD COLUMN price_breakdown JSON NULL AFTER commission_rate_snapshot,
  ADD COLUMN hold_expires_at DATETIME NULL AFTER price_breakdown,
  ADD COLUMN terms_accepted_at DATETIME NULL AFTER hold_expires_at,
  ADD UNIQUE KEY uq_bookings_manage_token (manage_token),
  ADD KEY idx_bookings_hold (status, hold_expires_at);

ALTER TABLE booking_rooms
  ADD COLUMN adults SMALLINT UNSIGNED NOT NULL DEFAULT 1 AFTER unit_id,
  ADD COLUMN children SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER adults,
  ADD COLUMN extras_total DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER nightly_rates;
