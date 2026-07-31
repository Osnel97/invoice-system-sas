-- insert-admin.sql - Creates the FIRST login account directly in the database.
-- Run this in phpMyAdmin's SQL tab AFTER importing database.sql (or migrate.sql).
--
-- There is no "create first admin" screen in the app - that's intentional.
-- An unauthenticated account-creation form is a security liability, so the
-- very first account always has to be created this way, by whoever has
-- direct database access.
--
-- A strong password has already been generated for you (see the chat message
-- that came with this file). The hash below is that password run through
-- bcrypt (cost 12) - the same algorithm PHP's password_hash() uses, so the
-- app can verify it normally. must_change_password=1 forces a change on
-- first login, so this generated password is never used long-term.

-- (The plaintext password is intentionally not written here - it only
-- ever existed in the chat message that came with this file.)
-- CHANGE THE EMAIL ADDRESS BELOW to your real one before running this.

USE invoice_system;

INSERT INTO users (name, email, password_hash, role_id, active, must_change_password)
VALUES (
    'Admin',
    'nellysjonathan12@gmail.com',                -- <-- CHANGE THIS to your real email
    '$2b$12$CNlga0FQF6Iw.o0qhIEePO9eFBFyXEHxx4s1b2/RBOcoLdhSM8jru',
    1,                                   -- role_id 1 = Administrator (full access)
    1,
    1
);

SELECT 'Admin account created. Log in, then change your password immediately (you will be forced to).' AS result;
