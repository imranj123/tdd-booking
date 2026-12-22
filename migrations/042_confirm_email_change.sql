-- A new login email only takes effect once a link sent to it is opened.
ALTER TABLE password_tokens
  MODIFY purpose ENUM('reset','invite','email') NOT NULL,
  ADD COLUMN new_email VARCHAR(190) NULL AFTER purpose;
