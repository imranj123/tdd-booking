-- Phase 8: experiences and transfers with local suppliers. Only adds columns.
ALTER TABLE addons ADD COLUMN category VARCHAR(20) NOT NULL DEFAULT 'extra';
ALTER TABLE addons ADD COLUMN supplier_name VARCHAR(120) NULL;
ALTER TABLE addons ADD COLUMN supplier_phone VARCHAR(40) NULL;
ALTER TABLE addons ADD COLUMN supplier_email VARCHAR(190) NULL;
