SET FOREIGN_KEY_CHECKS = 0;

ALTER TABLE bookings
  MODIFY COLUMN user_id INT UNSIGNED NULL,
  ADD COLUMN guest_name  VARCHAR(255) NULL AFTER user_id,
  ADD COLUMN guest_email VARCHAR(200) NULL AFTER guest_name,
  ADD COLUMN guest_token CHAR(64)     NULL AFTER guest_email,
  ADD COLUMN attendees   JSON         NULL AFTER guest_token,
  ADD UNIQUE KEY uq_booking_guest_token (guest_token),
  ADD KEY idx_booking_guest_email (guest_email);

ALTER TABLE tickets
  MODIFY COLUMN user_id INT UNSIGNED NULL,
  ADD COLUMN attendee_name  VARCHAR(255) NULL AFTER qr_token,
  ADD COLUMN attendee_email VARCHAR(200) NULL AFTER attendee_name,
  ADD KEY idx_tickets_attendee_email (attendee_email);

SET FOREIGN_KEY_CHECKS = 1;