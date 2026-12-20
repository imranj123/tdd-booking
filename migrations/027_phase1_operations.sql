-- Phase 1: feature flags, sealed activity log, scheduled job history and health alerts.

CREATE TABLE feature_flags (
  name VARCHAR(50) NOT NULL PRIMARY KEY,
  mode ENUM('off','selected','on') NOT NULL DEFAULT 'off',
  updated_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE property_features (
  property_id INT UNSIGNED NOT NULL,
  feature VARCHAR(50) NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (property_id, feature),
  KEY idx_property_features_feature (feature),
  CONSTRAINT fk_property_features_property FOREIGN KEY (property_id) REFERENCES properties (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Entries up to this ID were written before seals existed; every later one must have a seal.
ALTER TABLE activity_logs ADD COLUMN seal CHAR(64) NULL AFTER ip;
INSERT INTO platform_settings (name, value) SELECT 'activity_unsealed_up_to', COALESCE(MAX(id), 0) FROM activity_logs;

CREATE TABLE job_runs (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  job VARCHAR(30) NOT NULL,
  status ENUM('running','ok','failed') NOT NULL DEFAULT 'running',
  summary VARCHAR(500) NULL,
  started_at DATETIME NOT NULL,
  finished_at DATETIME NULL,
  KEY idx_job_runs_job (job, status, finished_at),
  KEY idx_job_runs_started (started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE health_alerts (
  name VARCHAR(50) NOT NULL PRIMARY KEY,
  since DATETIME NOT NULL,
  alerted_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
