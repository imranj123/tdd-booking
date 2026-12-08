-- Session 7: languages, display currencies, SEO, analytics, photo categories, videos.
ALTER TABLE properties
  ADD COLUMN languages VARCHAR(60) NOT NULL DEFAULT 'en,de,fr,ru,zh' AFTER allow_deal_stacking,
  ADD COLUMN display_currencies VARCHAR(80) NOT NULL DEFAULT 'USD,EUR,GBP,AUD,INR,CNY,RUB' AFTER languages,
  ADD COLUMN seo_title VARCHAR(160) NULL AFTER display_currencies,
  ADD COLUMN seo_description VARCHAR(300) NULL AFTER seo_title,
  ADD COLUMN video_url VARCHAR(255) NULL AFTER seo_description,
  ADD COLUMN ga4_id VARCHAR(30) NULL AFTER video_url,
  ADD COLUMN meta_pixel_id VARCHAR(30) NULL AFTER ga4_id;

ALTER TABLE room_types
  ADD COLUMN seo_title VARCHAR(160) NULL,
  ADD COLUMN seo_description VARCHAR(300) NULL,
  ADD COLUMN video_url VARCHAR(255) NULL;

ALTER TABLE property_photos ADD COLUMN category VARCHAR(20) NULL;
ALTER TABLE room_type_photos ADD COLUMN category VARCHAR(20) NULL;

ALTER TABLE bookings
  ADD COLUMN lang VARCHAR(5) NOT NULL DEFAULT 'en' AFTER guest_country,
  ADD COLUMN analytics_purchase_at DATETIME NULL;

-- Property content in other languages. English lives in the normal columns; missing rows fall back to it.
CREATE TABLE translations (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  property_id INT UNSIGNED NOT NULL,
  entity_type VARCHAR(20) NOT NULL,
  entity_id INT UNSIGNED NOT NULL,
  field VARCHAR(40) NOT NULL,
  lang VARCHAR(5) NOT NULL,
  text TEXT NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_translations (property_id, entity_type, entity_id, field, lang),
  KEY idx_translations_lang (property_id, lang),
  CONSTRAINT fk_translations_property FOREIGN KEY (property_id) REFERENCES properties (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Platform-wide exchange rates (1 base = rate quote). Display only; bookings are always charged in the property currency.
CREATE TABLE exchange_rates (
  base CHAR(3) NOT NULL,
  quote CHAR(3) NOT NULL,
  rate DECIMAL(20,8) NOT NULL,
  fetched_at DATETIME NOT NULL,
  PRIMARY KEY (base, quote)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
