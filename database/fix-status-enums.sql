-- =====================================================
-- FIX STATUS COLUMNS: users.status and orders.status
-- =====================================================
-- WHY: the PHP code saves status values that the original tables did not allow:
--   * users.status  -> 'inactive'  (Manage Users "Inactive", Delete User soft delete / restore)
--   * orders.status -> 'processing' and 'shipped'  (Order Details / Edit Order dropdowns)
-- In non-strict mode MySQL/MariaDB silently stored '' (empty) instead, so:
--   deactivated users showed a blank status, "Restore user" never worked,
--   and choosing "Shipped" blanked the order's status.
-- In strict mode the same actions failed with a database error.
--
-- HOW TO RUN (local XAMPP or live hosting):
--   phpMyAdmin -> select the `inventory_management` database -> SQL tab -> paste this file -> Go
--   or: mysql -u root -p inventory_management < database/fix-status-enums.sql
-- Safe to run more than once. Back up the database first.
--
-- Each column is first changed to VARCHAR so that any existing '' values can be
-- repaired before the new ENUM is applied (an ENUM change fails in strict mode
-- while invalid '' values are still present).
-- =====================================================

-- ---------- 1. users.status ----------
ALTER TABLE `users` MODIFY COLUMN `status` VARCHAR(20) DEFAULT 'active';

-- Users saved as '' were deactivated before this fix, so they become 'inactive'
UPDATE `users` SET `status` = 'inactive' WHERE `status` = '' OR `status` IS NULL;

ALTER TABLE `users` MODIFY COLUMN `status` ENUM('active','blocked','inactive') DEFAULT 'active';

-- ---------- 2. orders.status ----------
ALTER TABLE `orders` MODIFY COLUMN `status` VARCHAR(20) DEFAULT 'pending';

-- Orders blanked by the old bug: we cannot know if 'processing' or 'shipped' was chosen.
-- This list shows them; they are set to 'pending' below so an admin can set the right
-- status again in Order Details -> Update Status.
SELECT `id`, `user_id`, `total_amount`, `created_at` AS `blank_status_orders_reset_to_pending`
FROM `orders`
WHERE `status` = '' OR `status` IS NULL;

UPDATE `orders` SET `status` = 'pending' WHERE `status` = '' OR `status` IS NULL;

ALTER TABLE `orders` MODIFY COLUMN `status` ENUM('pending','processing','shipped','completed','cancelled') DEFAULT 'pending';

-- ---------- 3. Check the result ----------
SELECT 'users' AS `table_name`, `status`, COUNT(*) AS `rows` FROM `users` GROUP BY `status`
UNION ALL
SELECT 'orders', `status`, COUNT(*) FROM `orders` GROUP BY `status`;
