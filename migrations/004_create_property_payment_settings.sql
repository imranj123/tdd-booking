-- merchant_secret is encrypted at rest by the app (AES-256-GCM, APP_KEY). Never store it in plain text.
CREATE TABLE property_payment_settings (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  property_id INT UNSIGNED NOT NULL,
  provider ENUM('payhere') NOT NULL DEFAULT 'payhere',
  merchant_id VARCHAR(64) NULL,
  merchant_secret TEXT NULL,
  mode ENUM('sandbox','live') NOT NULL DEFAULT 'sandbox',
  is_enabled TINYINT(1) NOT NULL DEFAULT 0,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_payment_settings_property (property_id),
  CONSTRAINT fk_payment_settings_property FOREIGN KEY (property_id) REFERENCES properties (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
