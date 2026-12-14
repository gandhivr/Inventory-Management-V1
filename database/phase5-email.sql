-- =====================================================================
-- Phase 5 (email): the email_log table
-- =====================================================================
-- Every email the shop sends (welcome, order confirmation, seller order
-- notice, order status, seller approval, test) is saved here first and
-- then sent at the end of the page. Admins see the list on admin-emails.php
-- (preview, status, error, retry).
--
-- Run this ONCE on a database that was created from an older
-- inventory_management.sql (for example your live site), in phpMyAdmin:
--   select the database -> Import -> choose this file -> Go.
--
-- It is safe to run again: every step checks first and skips what already exists.
--
-- Run these first if you have not run them yet:
--   database/fix-status-enums.sql, database/add-product-categories.sql,
--   database/phase2-buyers.sql, database/phase4-admin.sql
-- =====================================================================

SET NAMES utf8mb4;

-- ---------------------------------------------------------------------
-- 1. The table. status:
--      queued  = saved, waiting to be sent at the end of the page
--      sent    = the mail server accepted it
--      failed  = sending failed (see error); an admin can retry it
--      logged  = MAIL_DRIVER is 'log': only saved here, nothing was sent
--    No foreign keys: the log is kept even if a user or order is deleted.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `email_log` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `to_email` varchar(254) NOT NULL,
  `to_name` varchar(100) NOT NULL DEFAULT '',
  `subject` varchar(255) NOT NULL DEFAULT '',
  `template` varchar(40) NOT NULL DEFAULT '',
  `related_type` varchar(20) NOT NULL DEFAULT '',
  `related_id` int(11) NULL DEFAULT NULL,
  `html` mediumtext NOT NULL,
  `text` mediumtext NOT NULL,
  `status` enum('queued','sent','failed','logged') NOT NULL DEFAULT 'queued',
  `error` varchar(255) NOT NULL DEFAULT '',
  `attempts` int(11) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `sent_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ---------------------------------------------------------------------
-- 2. Indexes (added one by one, so an older copy of the table gets them too)
-- ---------------------------------------------------------------------
SET @done := (SELECT COUNT(*) FROM information_schema.STATISTICS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'email_log' AND INDEX_NAME = 'email_created');
SET @sql := IF(@done = 0,
  'ALTER TABLE `email_log` ADD INDEX `email_created` (`created_at`)',
  'SELECT ''index email_created already exists - skipped'' AS info');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @done := (SELECT COUNT(*) FROM information_schema.STATISTICS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'email_log' AND INDEX_NAME = 'email_status');
SET @sql := IF(@done = 0,
  'ALTER TABLE `email_log` ADD INDEX `email_status` (`status`, `created_at`)',
  'SELECT ''index email_status already exists - skipped'' AS info');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @done := (SELECT COUNT(*) FROM information_schema.STATISTICS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'email_log' AND INDEX_NAME = 'email_template');
SET @sql := IF(@done = 0,
  'ALTER TABLE `email_log` ADD INDEX `email_template` (`template`, `created_at`)',
  'SELECT ''index email_template already exists - skipped'' AS info');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @done := (SELECT COUNT(*) FROM information_schema.STATISTICS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'email_log' AND INDEX_NAME = 'email_to');
SET @sql := IF(@done = 0,
  'ALTER TABLE `email_log` ADD INDEX `email_to` (`to_email`)',
  'SELECT ''index email_to already exists - skipped'' AS info');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @done := (SELECT COUNT(*) FROM information_schema.STATISTICS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'email_log' AND INDEX_NAME = 'email_related');
SET @sql := IF(@done = 0,
  'ALTER TABLE `email_log` ADD INDEX `email_related` (`related_type`, `related_id`)',
  'SELECT ''index email_related already exists - skipped'' AS info');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Result check
SELECT 'email_log rows' AS `check`, COUNT(*) AS `rows` FROM `email_log`
UNION ALL SELECT 'email_log indexes', COUNT(DISTINCT INDEX_NAME) FROM information_schema.STATISTICS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'email_log';
