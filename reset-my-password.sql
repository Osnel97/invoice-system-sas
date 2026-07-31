-- reset-my-password.sql - Resets the password for user id 1 (osnel,
-- nellysjonathan12@gmail.com) directly in the database, bypassing the app.
-- Run this once in phpMyAdmin's SQL tab, then delete/ignore this file.
--
-- The hash below is the password that was shown to you in chat when this
-- file was generated, run through bcrypt (cost 12) - the same algorithm
-- PHP's password_hash() uses, so the app verifies it normally.
-- must_change_password=1 forces you to set your own password immediately
-- after logging in with it. This also clears any lockout state and
-- failed-attempt counter, in case those were set.
-- (The plaintext password is intentionally not written here - it only
-- ever existed in the chat message and, briefly, in your own memory/notes.)

USE invoice_system;

UPDATE users
SET password_hash = '$2b$12$NZkunmSlcjhfov0F7miZPOsbz2qqdAWixjyVZLvCBVZlgEpNe1phi',
    must_change_password = 1,
    failed_login_attempts = 0,
    locked_until = NULL
WHERE id = 1;

SELECT 'Password reset for user id 1. Log in with the new password, you will be forced to change it.' AS result;
