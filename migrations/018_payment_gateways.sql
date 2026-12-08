-- A property can now connect several payment gateways: one row per (property, provider).
-- Non-secret values go in `config` (JSON). Secret values go in `secrets`: one JSON object encrypted by the app
-- (AES-256-GCM, APP_KEY, bound to property + provider). Secrets saved under the old layout can't be re-encrypted
-- in SQL, so they are dropped and that gateway is switched off until the secret is entered again.
RENAME TABLE property_payment_settings TO property_payment_gateways;

ALTER TABLE property_payment_gateways
  MODIFY provider VARCHAR(30) NOT NULL,
  ADD COLUMN config JSON NULL AFTER provider,
  ADD COLUMN secrets TEXT NULL AFTER config,
  ADD COLUMN sort_order INT NOT NULL DEFAULT 0 AFTER is_enabled,
  ADD COLUMN created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP;

ALTER TABLE property_payment_gateways ADD UNIQUE KEY uq_payment_gateways (property_id, provider);
ALTER TABLE property_payment_gateways DROP INDEX uq_payment_settings_property;

UPDATE property_payment_gateways SET config = JSON_OBJECT('merchant_id', merchant_id) WHERE merchant_id IS NOT NULL;
UPDATE property_payment_gateways SET is_enabled = 0 WHERE merchant_secret IS NOT NULL;
DELETE FROM property_payment_gateways WHERE merchant_id IS NULL AND merchant_secret IS NULL;

ALTER TABLE property_payment_gateways DROP COLUMN merchant_id, DROP COLUMN merchant_secret;
