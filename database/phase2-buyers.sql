-- =====================================================================
-- Phase 2 (buyers): wishlist, product reviews and order tracking
-- =====================================================================
-- Run this ONCE on a database that was created from an older
-- inventory_management.sql (for example your live site), in phpMyAdmin:
--   select the database -> Import -> choose this file -> Go.
--
-- It is safe to run again: tables are only created when they are missing,
-- and the order history is only filled in for orders that have none yet.
-- A brand-new install from inventory_management.sql already includes all of this.
--
-- Run database/add-product-categories.sql first if you have not run it yet.
-- =====================================================================

SET NAMES utf8mb4;

-- ---------------------------------------------------------------------
-- 1. Wishlist: products a buyer saved for later (one row per buyer + product)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `wishlist` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `product_id` int(11) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `wishlist_user_product` (`user_id`, `product_id`),
  KEY `wishlist_product` (`product_id`),
  CONSTRAINT `wishlist_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `wishlist_product_fk` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ---------------------------------------------------------------------
-- 2. Product reviews: 1-5 stars + optional text.
--    One review per buyer per product (editing replaces it).
--    Only buyers with a delivered (completed) order for the product can review;
--    the website checks that before saving.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `product_reviews` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `product_id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `rating` tinyint(3) UNSIGNED NOT NULL,
  `title` varchar(120) NOT NULL DEFAULT '',
  `body` text NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `review_product_user` (`product_id`, `user_id`),
  KEY `review_user` (`user_id`),
  CONSTRAINT `review_product_fk` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE,
  CONSTRAINT `review_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ---------------------------------------------------------------------
-- 3. Order status history: every status change with its time,
--    used for the tracking timeline (Placed -> Processing -> Shipped -> Delivered).
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `order_status_history` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `order_id` int(11) NOT NULL,
  `status` enum('pending','processing','shipped','completed','cancelled') NOT NULL,
  `changed_by` int(11) NULL DEFAULT NULL,
  `note` varchar(255) NOT NULL DEFAULT '',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `history_order` (`order_id`, `created_at`),
  KEY `history_user` (`changed_by`),
  CONSTRAINT `history_order_fk` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `history_user_fk` FOREIGN KEY (`changed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Existing orders get one "Order placed" entry at the time they were created,
-- so their timeline has a starting point. Orders that already have history are skipped.
INSERT INTO `order_status_history` (`order_id`, `status`, `changed_by`, `note`, `created_at`)
SELECT o.`id`, 'pending', o.`user_id`, 'Order placed', o.`created_at`
FROM `orders` o
WHERE NOT EXISTS (SELECT 1 FROM `order_status_history` h WHERE h.`order_id` = o.`id`);

-- Result check: one row per table with its row count
SELECT 'wishlist' AS `table_name`, COUNT(*) AS `rows` FROM `wishlist`
UNION ALL SELECT 'product_reviews', COUNT(*) FROM `product_reviews`
UNION ALL SELECT 'order_status_history', COUNT(*) FROM `order_status_history`;
