-- ============================================================================
--  Optional: create the database and the application user.
--  Only needed where you have administrator rights (local XAMPP/MAMP, your own
--  server). On shared or university hosting the database and user are created for
--  you in the control panel, so skip this file and go straight to schema.mysql.sql.
--
--  Run:  mysql -u root -p < create_database.sql
--  Then: mysql -u clf_user -p campus_lost_found < schema.mysql.sql
--        mysql -u clf_user -p campus_lost_found < seed.sql
--
--  Change the database name, user name and password below before running.
-- ============================================================================
CREATE DATABASE IF NOT EXISTS campus_lost_found
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE USER IF NOT EXISTS 'clf_user'@'localhost' IDENTIFIED BY 'change-me';
GRANT SELECT, INSERT, UPDATE, DELETE ON campus_lost_found.* TO 'clf_user'@'localhost';
FLUSH PRIVILEGES;
