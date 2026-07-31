-- reset-admin-password.sql - Resets ANY account's password directly in the
-- database. Use this when a password is lost/forgotten - by design, no
-- plaintext password is ever stored anywhere (not in this file, not in the
-- database, not in any log), so "I forgot it" always means "generate a new
-- one and overwrite the hash," never "look it up."
--
-- Steps:
--   1. Generate a new bcrypt hash (cost 12, same algorithm the app uses).
--      Easiest from any machine with PHP:
--          php -r "echo password_hash('your-new-strong-password', PASSWORD_BCRYPT, ['cost' => 12]);"
--      Or with Python (if PHP isn't handy):
--          python3 -c "import bcrypt; print(bcrypt.hashpw(b'your-new-strong-password', bcrypt.gensalt(rounds=12)).decode())"
--   2. Paste that hash below, replacing the placeholder.
--   3. Change the email below to the account you're resetting.
--   4. Run this file against the database (see the two commands below for
--      XAMPP vs Docker).
--
-- XAMPP: phpMyAdmin -> SQL tab -> paste contents -> Go
-- Docker: docker compose exec -T db mariadb -uroot -p"$(grep DB_ROOT_PASSWORD .env | cut -d= -f2)" invoice_system < reset-admin-password.sql
--   (note: the client binary is "mariadb", not "mysql" - newer MariaDB
--   images dropped the old mysql/mysqladmin/mysqldump names in favor of
--   mariadb/mariadb-admin/mariadb-dump)

USE invoice_system;

UPDATE users
SET password_hash = '$2y$12$REPLACE.WITH.A.FRESH.BCRYPT.HASH.GENERATED.ABOVE',
    must_change_password = 1,
    active = 1
WHERE email = 'someone@example.com';   -- <-- CHANGE THIS to the account being reset

SELECT 'Password reset. Log in with the new password, then change it immediately.' AS result;
