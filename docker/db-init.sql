-- Runs once, as root, on the database container's first boot.
--
-- MySQL's MYSQL_USER only gets privileges on MYSQL_DATABASE, so the
-- app user cannot create the aop_mkt stand-in the login reads. These
-- two statements are the whole reason this file exists.
--
-- aop_mkt here is a stand-in holding only the four unit logins. On the
-- office network, MKT_DB_* points at the real marketing database
-- instead and this one is never touched.

CREATE DATABASE IF NOT EXISTS aop_mkt CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
GRANT ALL PRIVILEGES ON aop_mkt.* TO 'anwar'@'%';
FLUSH PRIVILEGES;
