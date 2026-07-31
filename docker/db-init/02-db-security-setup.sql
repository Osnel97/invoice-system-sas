-- 02-db-security-setup.sql - Docker version of db-security-setup.sql.
--
-- Runs automatically the FIRST time the "db" container starts with an empty
-- data volume (that's how docker-entrypoint-initdb.d works - MariaDB's
-- official image executes every .sql/.sh file in this folder, in filename
-- order, only on a fresh/empty database).
--
-- The one difference from the plain-XAMPP version of this file: the host
-- part of the account is '%' (any host) instead of 'localhost'. In Docker,
-- the app and database run in separate containers connected over an
-- internal Docker network - the app never actually connects as
-- "localhost", so a user restricted to 'localhost' would reject every
-- connection from the app container. This is still safe: the database
-- container's port is never published to the host or the internet in
-- docker-compose.yml, so 'invoice_app'@'%' is only ever reachable from
-- inside this app's own private Docker network, not from outside it.

CREATE USER IF NOT EXISTS 'invoice_app'@'%' IDENTIFIED BY 'a=I8rkd*a-q6t7Wn8zJMXp8d';

-- Same least-privilege grant as the XAMPP setup: only the four
-- data-manipulation privileges the app needs at runtime. No
-- CREATE/ALTER/DROP/INDEX (schema changes happen via 01-database.sql /
-- migrate.sql), no GRANT OPTION, no FILE, no SUPER, no access to any other
-- database.
GRANT SELECT, INSERT, UPDATE, DELETE ON invoice_system.* TO 'invoice_app'@'%';

FLUSH PRIVILEGES;
