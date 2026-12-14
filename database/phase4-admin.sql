-- =====================================================================
-- Phase 4 (admin): seller approval, hidden products and the activity log
-- =====================================================================
-- Run this ONCE on a database that was created from an older
-- inventory_management.sql (for example your live site), in phpMyAdmin:
--   select the database -> Import -> choose this file -> Go.
--
-- It is safe to run again: every step checks first and skips what already exists.
-- A brand-new install from inventory_management.sql already includes all of this.
--
-- Run these first if you have not run them yet:
--   database/fix-status-enums.sql, database/add-product-categories.sql,
--   database/phase2-buyers.sql
-- =====================================================================

SET NAMES utf8mb4;

-- ---------------------------------------------------------------------
-- 1. Seller approval: new sellers start as 'pending'; their products stay
--    out of the shop until an admin approves the store.
--    Sellers that already exist are approved when the column is first added,
--    so nothing disappears from a running shop.
-- ---------------------------------------------------------------------
SET @done := (SELECT COUNT(*) FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'supplier_profile' AND COLUMN_NAME = 'approval_status');
SET @sql := IF(@done = 0,
  'ALTER TABLE `supplier_profile`
     ADD COLUMN `approval_status` ENUM(''pending'',''approved'',''rejected'') NOT NULL DEFAULT ''pending'',
     ADD COLUMN `reviewed_at` TIMESTAMP NULL DEFAULT NULL,
     ADD COLUMN `reviewed_by` INT(11) NULL DEFAULT NULL,
     ADD COLUMN `review_note` VARCHAR(255) NOT NULL DEFAULT ''''',
  'SELECT ''supplier_profile.approval_status already exists - skipped'' AS info');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql := IF(@done = 0,
  'UPDATE `supplier_profile` SET `approval_status` = ''approved'', `reviewed_at` = NOW(), `review_note` = ''Approved automatically (seller existed before approval was added)''',
  'SELECT ''existing sellers already have an approval status - skipped'' AS info');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @done := (SELECT COUNT(*) FROM information_schema.STATISTICS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'supplier_profile' AND INDEX_NAME = 'supplier_profile_approval');
SET @sql := IF(@done = 0,
  'ALTER TABLE `supplier_profile` ADD INDEX `supplier_profile_approval` (`user_id`, `approval_status`)',
  'SELECT ''index supplier_profile_approval already exists - skipped'' AS info');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------
-- 2. Hidden products: an admin can take a product out of the shop
--    (with a reason the seller can see) without deleting it.
-- ---------------------------------------------------------------------
SET @done := (SELECT COUNT(*) FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'is_hidden');
SET @sql := IF(@done = 0,
  'ALTER TABLE `products`
     ADD COLUMN `is_hidden` TINYINT(1) NOT NULL DEFAULT 0,
     ADD COLUMN `hidden_reason` VARCHAR(255) NOT NULL DEFAULT '''',
     ADD COLUMN `hidden_at` TIMESTAMP NULL DEFAULT NULL,
     ADD COLUMN `hidden_by` INT(11) NULL DEFAULT NULL',
  'SELECT ''products.is_hidden already exists - skipped'' AS info');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------
-- 3. Activity log: who did what, and when (admin actions, seller approvals,
--    order status changes, sign-ins). Rows are kept even if the user is
--    deleted later, so there is no foreign key on actor_id.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `activity_log` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `actor_id` int(11) NULL DEFAULT NULL,
  `actor_name` varchar(100) NOT NULL DEFAULT '',
  `actor_role` varchar(20) NOT NULL DEFAULT '',
  `action` varchar(50) NOT NULL,
  `target_type` varchar(30) NOT NULL DEFAULT '',
  `target_id` int(11) NULL DEFAULT NULL,
  `details` varchar(500) NOT NULL DEFAULT '',
  `ip` varchar(45) NOT NULL DEFAULT '',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `activity_created` (`created_at`),
  KEY `activity_action` (`action`, `created_at`),
  KEY `activity_actor` (`actor_id`, `created_at`),
  KEY `activity_target` (`target_type`, `target_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Result check
SELECT 'sellers approved' AS `check`, COUNT(*) AS `rows` FROM `supplier_profile` WHERE `approval_status` = 'approved'
UNION ALL SELECT 'sellers pending', COUNT(*) FROM `supplier_profile` WHERE `approval_status` = 'pending'
UNION ALL SELECT 'hidden products', COUNT(*) FROM `products` WHERE `is_hidden` = 1
UNION ALL SELECT 'activity_log rows', COUNT(*) FROM `activity_log`;
