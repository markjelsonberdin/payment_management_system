-- Creates the first MIS Admin in a new pms_core_db. Copy this file, fill in the values,
-- run it once, then delete your copy. Do not commit a copy with real values.
--
-- Make the password hash from a terminal, then paste the result below:
--   php -r "echo password_hash('your-temporary-password', PASSWORD_DEFAULT), PHP_EOL;"
--
-- must_change_password = 1 makes the account choose a new password at first sign-in.

INSERT INTO `users` (`username`, `email`, `password_hash`, `full_name`, `role_key`, `status`, `must_change_password`)
VALUES ('REPLACE_USERNAME', 'REPLACE_EMAIL', 'REPLACE_PASSWORD_HASH', 'REPLACE_FULL_NAME', 'mis_admin', 'active', 1);
