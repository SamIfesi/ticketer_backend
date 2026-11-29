ALTER TABLE users
  ADD COLUMN terms_accepted_at DATETIME NULL DEFAULT NULL AFTER email_verified_at;