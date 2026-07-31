-- db-security-setup.sql - Database-level hardening, step 1: stop the app
-- from connecting as MySQL "root" with no password.
--
-- Right now db.php connects as root/"" (empty password) - the XAMPP default.
-- That account has FULL privileges over every database on the server, not
-- just invoice_system, and has no password at all. If the app were ever
-- compromised (e.g. a future bug), the attacker would get the same access
-- as a full database administrator.
--
-- This script creates a dedicated, least-privilege account for the app
-- itself: it can only read/write data (SELECT, INSERT, UPDATE, DELETE) in
-- the invoice_system database - it CANNOT create/drop/alter tables, create
-- other users, grant privileges, read/write files on the server (FILE
-- privilege), or touch any other database. That way, even in a worst-case
-- app-level compromise, the blast radius is limited to row data, not the
-- whole server.
--
-- Run this once in phpMyAdmin's SQL tab (select the invoice_system database
-- first, or just leave it - CREATE USER/GRANT don't need a database
-- selected). Safe to run more than once (uses IF NOT EXISTS / OR REPLACE
-- where MySQL/MariaDB support it).

CREATE USER IF NOT EXISTS 'invoice_app'@'localhost' IDENTIFIED BY 'a=I8rkd*a-q6t7Wn8zJMXp8d';

-- Only the four data-manipulation privileges the app actually needs at
-- runtime. Deliberately no CREATE/ALTER/DROP/INDEX (schema changes only
-- ever happen via database.sql/migrate.sql, run by you as root), no GRANT
-- OPTION, no FILE, no SUPER, no access to any other database.
GRANT SELECT, INSERT, UPDATE, DELETE ON invoice_system.* TO 'invoice_app'@'localhost';

FLUSH PRIVILEGES;

SELECT 'invoice_app user created. Now update db.php to connect as this user instead of root (see the paired code change), then test login on the site before doing anything else.' AS result;
