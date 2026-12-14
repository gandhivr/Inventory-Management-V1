-- ============================================================================
-- Phase 1 storefront: link every product to a category
-- ----------------------------------------------------------------------------
-- For a database that was created BEFORE this change (for example the live site):
-- phpMyAdmin > select the database > Import (or SQL tab > paste) > Go.
-- A fresh install from inventory_management.sql already contains all of this.
--
-- Safe to run more than once: every step first checks whether it was already done
-- and skips it if so. Works on MySQL 5.7/8 and MariaDB 10.x.
-- ============================================================================

-- 1. Shop-friendly category names (the categories table was not used by any page before)
UPDATE `categories` SET `name` = 'Fashion',            `description` = 'Clothing, footwear and accessories'     WHERE `id` = 2;
UPDATE `categories` SET `name` = 'Books & Stationery', `description` = 'Books, notebooks and study supplies'    WHERE `id` = 3;
UPDATE `categories` SET `name` = 'Home & Kitchen',     `description` = 'Kitchenware, decor and home essentials' WHERE `id` = 4;
UPDATE `categories` SET `name` = 'Sports & Fitness',   `description` = 'Sports equipment and fitness gear'      WHERE `id` = 5;

-- 2. New column: which category a product belongs to (NULL = not set yet). Added only if missing.
SET @done := (SELECT COUNT(*) FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'category_id');
SET @sql := IF(@done = 0,
    'ALTER TABLE `products` ADD COLUMN `category_id` int(11) DEFAULT NULL',
    'SELECT ''products.category_id already exists - skipped'' AS step_2');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Index on the new column (makes "show this category" fast). Added only if missing.
SET @done := (SELECT COUNT(*) FROM information_schema.STATISTICS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND INDEX_NAME = 'category_id');
SET @sql := IF(@done = 0,
    'ALTER TABLE `products` ADD KEY `category_id` (`category_id`)',
    'SELECT ''index category_id already exists - skipped'' AS step_2b');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- If a category is ever deleted, its products simply become "uncategorised" instead of being deleted.
-- Added only if missing.
SET @done := (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
              WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'products'
                AND CONSTRAINT_NAME = 'products_category_fk' AND CONSTRAINT_TYPE = 'FOREIGN KEY');
SET @sql := IF(@done = 0,
    'ALTER TABLE `products` ADD CONSTRAINT `products_category_fk` FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`) ON DELETE SET NULL',
    'SELECT ''foreign key products_category_fk already exists - skipped'' AS step_2c');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 3. Put the existing products into their categories.
--    Only products that have NO category yet are changed, so running this again never
--    overwrites a category that a seller or admin has picked since.
UPDATE `products` SET `category_id` = 1 WHERE `category_id` IS NULL AND (`id` IN (3, 5, 6, 8, 9, 12, 15) OR `id` BETWEEN 17 AND 24); -- Electronics
UPDATE `products` SET `category_id` = 2 WHERE `category_id` IS NULL AND `id` BETWEEN 25 AND 32;                                        -- Fashion
UPDATE `products` SET `category_id` = 3 WHERE `category_id` IS NULL AND `id` BETWEEN 33 AND 40;                                        -- Books & Stationery
UPDATE `products` SET `category_id` = 4 WHERE `category_id` IS NULL AND (`id` IN (7, 10) OR `id` BETWEEN 41 AND 48);                    -- Home & Kitchen
UPDATE `products` SET `category_id` = 5 WHERE `category_id` IS NULL AND `id` BETWEEN 49 AND 56;                                        -- Sports & Fitness
UPDATE `products` SET `category_id` = 7 WHERE `category_id` IS NULL AND `id` BETWEEN 57 AND 64;                                        -- Beauty & Health

-- Check: products per category (the last result shown in phpMyAdmin)
SELECT c.`name`, COUNT(p.`id`) AS products
FROM `categories` c LEFT JOIN `products` p ON p.`category_id` = c.`id`
GROUP BY c.`id`, c.`name` ORDER BY c.`id`;
