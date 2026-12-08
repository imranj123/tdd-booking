-- Session 2: rooms, photos, amenities, rates, calendar.
-- weekend_nights: JSON list of weekday numbers (0 = Sunday … 6 = Saturday) whose NIGHT is a weekend night. NULL = Fri + Sat.
ALTER TABLE properties ADD COLUMN weekend_nights JSON NULL AFTER deposit_percent;

ALTER TABLE amenities
  ADD COLUMN category ENUM('room','bathroom','view','property') NOT NULL DEFAULT 'room' AFTER icon,
  ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1 AFTER sort_order;

ALTER TABLE room_type_photos ADD COLUMN thumb_path VARCHAR(255) NULL AFTER path;

CREATE TABLE property_photos (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  property_id INT UNSIGNED NOT NULL,
  path VARCHAR(255) NOT NULL,
  thumb_path VARCHAR(255) NULL,
  alt VARCHAR(255) NULL,
  sort_order INT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_property_photos (property_id, sort_order),
  CONSTRAINT fk_property_photos_property FOREIGN KEY (property_id) REFERENCES properties (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE availability_blocks
  ADD COLUMN note VARCHAR(255) NULL AFTER hold_expires_at,
  ADD COLUMN created_by INT UNSIGNED NULL AFTER note;

-- Common amenities (super admin can edit the list).
INSERT INTO amenities (name, icon, category, sort_order, created_at) VALUES
('Air conditioning','ac','room',1,NOW()),('Ceiling fan','fan','room',2,NOW()),('Wi-Fi','wifi','room',3,NOW()),
('TV','tv','room',4,NOW()),('Mini fridge','fridge','room',5,NOW()),('Tea & coffee','coffee','room',6,NOW()),
('Work desk','desk','room',7,NOW()),('In-room safe','safe','room',8,NOW()),('Wardrobe','wardrobe','room',9,NOW()),
('Balcony','balcony','room',10,NOW()),('Mosquito net','net','room',11,NOW()),
('Private bathroom','bath','bathroom',20,NOW()),('Hot water','water','bathroom',21,NOW()),('Bathtub','tub','bathroom',22,NOW()),
('Rain shower','shower','bathroom',23,NOW()),('Toiletries','toiletries','bathroom',24,NOW()),('Hair dryer','dryer','bathroom',25,NOW()),
('Mountain view','mountain','view',30,NOW()),('Garden view','garden','view',31,NOW()),('Pool view','pool','view',32,NOW()),
('Sea view','sea','view',33,NOW()),('Tea estate view','leaf','view',34,NOW()),
('Swimming pool','pool','property',40,NOW()),('Breakfast available','breakfast','property',41,NOW()),
('Breakfast included','breakfast','property',42,NOW()),('Free parking','parking','property',43,NOW()),
('Kitchen','kitchen','property',44,NOW()),('Restaurant','restaurant','property',45,NOW()),('Room service','bell','property',46,NOW()),
('Laundry','laundry','property',47,NOW()),('Airport transfer','car','property',48,NOW()),('BBQ area','bbq','property',49,NOW()),
('Garden','garden','property',50,NOW()),('Backup generator','power','property',51,NOW())
ON DUPLICATE KEY UPDATE icon = VALUES(icon), category = VALUES(category), sort_order = VALUES(sort_order);
