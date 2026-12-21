-- Self sign-up from the website: one row per sign-up, for the admin list and limits. Only adds a table.
CREATE TABLE signups (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  property_id INT UNSIGNED NULL,
  user_id INT UNSIGNED NULL,
  name VARCHAR(120) NOT NULL,
  email VARCHAR(190) NOT NULL,
  phone VARCHAR(40) NULL,
  property_name VARCHAR(150) NOT NULL,
  property_type VARCHAR(20) NOT NULL,
  city VARCHAR(100) NULL,
  rooms SMALLINT UNSIGNED NULL,
  outcome ENUM('created','existing_account','blocked') NOT NULL,
  ip_hash CHAR(64) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_signups_created (created_at),
  KEY idx_signups_ip (ip_hash, created_at),
  KEY idx_signups_email (email, created_at),
  CONSTRAINT fk_signups_property FOREIGN KEY (property_id) REFERENCES properties (id) ON DELETE SET NULL,
  CONSTRAINT fk_signups_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
