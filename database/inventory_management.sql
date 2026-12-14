-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1
-- Generation Time: Nov 21, 2025 at 07:33 PM
-- Server version: 10.4.32-MariaDB
-- PHP Version: 8.0.30

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `inventory_management`
--

-- --------------------------------------------------------

--
-- Table structure for table `activity_log`
--

CREATE TABLE `activity_log` (
  `id` int(11) NOT NULL,
  `actor_id` int(11) DEFAULT NULL,
  `actor_name` varchar(100) NOT NULL DEFAULT '',
  `actor_role` varchar(20) NOT NULL DEFAULT '',
  `action` varchar(50) NOT NULL,
  `target_type` varchar(30) NOT NULL DEFAULT '',
  `target_id` int(11) DEFAULT NULL,
  `details` varchar(500) NOT NULL DEFAULT '',
  `ip` varchar(45) NOT NULL DEFAULT '',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `buyer_profile`
--

CREATE TABLE `buyer_profile` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `address` text DEFAULT NULL,
  `phone` varchar(20) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `buyer_profile`
--

INSERT INTO `buyer_profile` (`id`, `user_id`, `address`, `phone`) VALUES
(1, 7, 'shrkhej', '1122334455'),
(2, 9, 'patan', '9265796638'),
(5, 17, 'uk gandhi', '9925457204');

-- --------------------------------------------------------

--
-- Table structure for table `cart`
--

CREATE TABLE `cart` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `product_id` int(11) NOT NULL,
  `quantity` int(11) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `cart`
--

INSERT INTO `cart` (`id`, `user_id`, `product_id`, `quantity`, `created_at`) VALUES
(3, 9, 5, 3, '2025-09-25 06:25:13');

-- --------------------------------------------------------

--
-- Table structure for table `categories`
--

CREATE TABLE `categories` (
  `id` int(11) NOT NULL,
  `name` varchar(100) NOT NULL,
  `description` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `categories`
--

INSERT INTO `categories` (`id`, `name`, `description`, `created_at`) VALUES
(1, 'Electronics', 'Electronic devices and accessories', '2025-09-29 16:35:21'),
(2, 'Fashion', 'Clothing, footwear and accessories', '2025-09-29 16:35:21'),
(3, 'Books & Stationery', 'Books, notebooks and study supplies', '2025-09-29 16:35:21'),
(4, 'Home & Kitchen', 'Kitchenware, decor and home essentials', '2025-09-29 16:35:21'),
(5, 'Sports & Fitness', 'Sports equipment and fitness gear', '2025-09-29 16:35:21'),
(6, 'Food & Beverages', 'Food items and beverages', '2025-09-29 16:35:21'),
(7, 'Beauty & Health', 'Beauty and health products', '2025-09-29 16:35:21'),
(8, 'Automotive', 'Car and vehicle accessories', '2025-09-29 16:35:21');

-- --------------------------------------------------------

--
-- Table structure for table `email_log`
--

CREATE TABLE `email_log` (
  `id` int(11) NOT NULL,
  `to_email` varchar(254) NOT NULL,
  `to_name` varchar(100) NOT NULL DEFAULT '',
  `subject` varchar(255) NOT NULL DEFAULT '',
  `template` varchar(40) NOT NULL DEFAULT '',
  `related_type` varchar(20) NOT NULL DEFAULT '',
  `related_id` int(11) DEFAULT NULL,
  `html` mediumtext NOT NULL,
  `text` mediumtext NOT NULL,
  `status` enum('queued','sent','failed','logged') NOT NULL DEFAULT 'queued',
  `error` varchar(255) NOT NULL DEFAULT '',
  `attempts` int(11) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `sent_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------
--
-- Table structure for table `orders`
--

CREATE TABLE `orders` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `total_amount` decimal(10,2) NOT NULL,
  `status` enum('pending','processing','shipped','completed','cancelled') DEFAULT 'pending',
  `shipping_name` varchar(255) DEFAULT NULL,
  `shipping_phone` varchar(30) DEFAULT NULL,
  `shipping_address` text DEFAULT NULL,
  `delivery_notes` varchar(500) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `orders`
--

INSERT INTO `orders` (`id`, `user_id`, `total_amount`, `status`, `created_at`) VALUES
(1, 9, 10000.00, 'completed', '2025-09-25 01:02:14'),
(2, 11, 5000.00, 'completed', '2025-09-26 04:00:31'),
(4, 17, 80.00, 'completed', '2025-11-10 15:52:25'),
(5, 17, 100.00, 'completed', '2025-11-10 15:59:09'),
(6, 11, 100.00, 'completed', '2025-11-15 17:31:44');

-- --------------------------------------------------------

--
-- Table structure for table `order_items`
--

CREATE TABLE `order_items` (
  `id` int(11) NOT NULL,
  `order_id` int(11) NOT NULL,
  `product_id` int(11) NOT NULL,
  `quantity` int(11) NOT NULL,
  `price` decimal(10,2) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `order_items`
--

INSERT INTO `order_items` (`id`, `order_id`, `product_id`, `quantity`, `price`) VALUES
(1, 1, 3, 1, 10000.00),
(2, 2, 5, 1, 5000.00),
(5, 4, 9, 1, 80.00),
(6, 5, 15, 1, 100.00),
(7, 6, 15, 1, 100.00);

-- --------------------------------------------------------

--
-- Table structure for table `order_status_history`
--

CREATE TABLE `order_status_history` (
  `id` int(11) NOT NULL,
  `order_id` int(11) NOT NULL,
  `status` enum('pending','processing','shipped','completed','cancelled') NOT NULL,
  `changed_by` int(11) DEFAULT NULL,
  `note` varchar(255) NOT NULL DEFAULT '',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `order_status_history`
--

INSERT INTO `order_status_history` (`id`, `order_id`, `status`, `changed_by`, `note`, `created_at`) VALUES
(1, 1, 'pending', 9, 'Order placed', '2025-09-25 01:02:14'),
(2, 2, 'pending', 11, 'Order placed', '2025-09-26 04:00:31'),
(3, 4, 'pending', 17, 'Order placed', '2025-11-10 15:52:25'),
(4, 5, 'pending', 17, 'Order placed', '2025-11-10 15:59:09'),
(5, 6, 'pending', 11, 'Order placed', '2025-11-15 17:31:44');

-- --------------------------------------------------------

--
-- Table structure for table `products`
--

CREATE TABLE `products` (
  `id` int(11) NOT NULL,
  `name` varchar(100) NOT NULL,
  `description` text DEFAULT NULL,
  `price` decimal(10,2) NOT NULL,
  `image` varchar(255) DEFAULT NULL,
  `supplier_id` int(11) DEFAULT NULL,
  `stock_quantity` int(11) DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `image_path` varchar(255) DEFAULT NULL,
  `is_deleted` tinyint(1) DEFAULT 0,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `category_id` int(11) DEFAULT NULL,
  `is_hidden` tinyint(1) NOT NULL DEFAULT 0,
  `hidden_reason` varchar(255) NOT NULL DEFAULT '',
  `hidden_at` timestamp NULL DEFAULT NULL,
  `hidden_by` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `products`
--

INSERT INTO `products` (`id`, `name`, `description`, `price`, `image`, `supplier_id`, `stock_quantity`, `created_at`, `image_path`, `is_deleted`, `deleted_at`, `category_id`) VALUES
(3, 'Apple Iphone 17', 'Apple Company', 10000.00, 'uploads/products/68d42c2b1aed1.jpeg', 8, 99, '2025-09-24 17:36:43', 'uploads/products/68dab980e1e76.jpeg', 0, NULL, 1),
(5, 'samsung s24 ultra', 'Best Phone Ever', 5000.00, 'uploads/products/68d49d5b57c56.jpeg', 8, 99, '2025-09-25 01:39:39', 'uploads/products/68dab97311da3.jpeg', 0, NULL, 1),
(6, 'laptop beg', 'it is safe bag which can protect are laptop', 70.00, 'uploads/products/68dacc2944845.jpeg', 13, 100, '2025-09-29 18:12:57', 'uploads/products/68dad416a15b4.jpeg', 0, NULL, 1),
(7, 'gamming chair', 'it is working and gamming chair', 80.00, 'uploads/products/68dacc60acf94.jpeg', 13, 100, '2025-09-29 18:13:52', 'uploads/products/68dad42677ba2.jpeg', 0, NULL, 4),
(8, 'multi laptop charger(asus)', 'with this chrger we can charge any laptop of asus', 50.00, 'uploads/products/68dacc94cbf26.jpeg', 8, 99, '2025-09-29 18:14:44', 'uploads/products/68dad436e51b1.jpeg', 0, NULL, 1),
(9, 'Amazon Hedephone', 'Headphones are personal audio devices, essentially miniature speakers that fit over or into the ears, converting electrical signals into sound waves for private listening. They are used with various electronic devices to listen to music, communicate, or focus on audio without disturbing others. Headphones come in several forms, including over-ear and in-ear types, and can be connected via cables or wirelessly using Bluetooth.', 80.00, 'uploads/products/68dacd4285a3f.jpeg', 14, 99, '2025-09-29 18:17:38', 'uploads/products/68dad450afb96.jpeg', 0, NULL, 1),
(10, 'Multi Tasking Table', 'multi tasking', 75.00, 'uploads/products/68dad05c6ab20.jpeg', 14, 100, '2025-09-29 18:30:52', 'uploads/products/68dad47763263.jpeg', 0, NULL, 4),
(12, 'macbook', 'apple Product', 100.00, 'uploads/products/68dad10d1ceb5.jpeg', 14, 98, '2025-09-29 18:33:49', 'uploads/products/68dad4608a873.jpeg', 0, NULL, 1),
(15, 'Mobile', 'lsjlJXN', 100.00, 'uploads/products/68e0b7e6e5bba.jpeg', 15, 98, '2025-10-04 06:00:06', NULL, 0, NULL, 1),
(17, 'Wireless Bluetooth Earbuds', 'True wireless earbuds with charging case, up to 24 hours of battery life and touch controls.', 1499.00, 'uploads/products/6b1d949cde4ec.jpg', 26, 120, '2026-12-12 18:38:20', NULL, 0, NULL, 1),
(18, '65W USB-C Fast Charger', 'Compact charger for laptops and phones with one USB-C and one USB-A port.', 1199.00, 'uploads/products/6b1d949f15a65.jpg', 26, 80, '2026-12-12 18:38:23', NULL, 0, NULL, 1),
(19, '10000mAh Power Bank', 'Slim power bank with dual USB output and LED battery indicator.', 999.00, 'uploads/products/6b1d94a13ca93.jpg', 26, 150, '2026-12-12 18:38:25', NULL, 0, NULL, 1),
(20, 'Smart Fitness Band', 'Tracks steps, heart rate and sleep. Water resistant with about 10 days of battery.', 2299.00, 'uploads/products/6b1d94a360b42.jpg', 26, 60, '2026-12-12 18:38:27', NULL, 0, NULL, 1),
(21, 'Mechanical Gaming Keyboard', 'RGB backlit mechanical keyboard with tactile switches and anti-ghosting.', 3499.00, 'uploads/products/6b1d94a588e37.jpg', 26, 40, '2026-12-12 18:38:29', NULL, 0, NULL, 1),
(22, 'Wireless Optical Mouse', 'Ergonomic 2.4 GHz wireless mouse with adjustable DPI and silent clicks.', 599.00, 'uploads/products/6b1d94a7af4fd.jpg', 26, 200, '2026-12-12 18:38:31', NULL, 0, NULL, 1),
(23, '32GB USB 3.0 Pen Drive', 'High-speed USB 3.0 flash drive with a metal body and key ring.', 449.00, 'uploads/products/6b1d94a9d7b81.jpg', 26, 250, '2026-12-12 18:38:33', NULL, 0, NULL, 1),
(24, 'Portable Bluetooth Speaker', 'Splash-proof speaker with deep bass, 12 hours of playtime and a built-in mic.', 1899.00, 'uploads/products/6b1d94ac05f37.jpg', 26, 70, '2026-12-12 18:38:36', NULL, 0, NULL, 1),
(25, 'Men\'s Cotton Casual Shirt', 'Regular-fit 100% cotton shirt in breathable fabric. Sizes S to XXL.', 899.00, 'uploads/products/6b1d94b05e4f2.jpg', 27, 100, '2026-12-12 18:38:40', NULL, 0, NULL, 2),
(26, 'Women\'s Printed Kurti', 'Rayon straight-cut kurti with block print and three-quarter sleeves.', 749.00, 'uploads/products/6b1d94b2831c4.jpg', 27, 90, '2026-12-12 18:38:42', NULL, 0, NULL, 2),
(27, 'Unisex Denim Jacket', 'Classic blue denim jacket with button front and two chest pockets.', 1999.00, 'uploads/products/6b1d94b4a80d8.jpg', 27, 45, '2026-12-12 18:38:44', NULL, 0, NULL, 2),
(28, 'Running Sports Shoes', 'Lightweight mesh running shoes with a cushioned sole and good grip.', 2499.00, 'uploads/products/6b1d94b6d0c9f.jpg', 27, 60, '2026-12-12 18:38:46', NULL, 0, NULL, 2),
(29, 'Men\'s Leather Wallet', 'Genuine leather bi-fold wallet with 6 card slots and a coin pocket.', 599.00, 'uploads/products/6b1d94b903c40.jpg', 27, 150, '2026-12-12 18:38:49', NULL, 0, NULL, 2),
(30, 'Round-Neck T-Shirts (Pack of 3)', 'Soft cotton t-shirts in black, white and grey.', 999.00, 'uploads/products/6b1d94bb2932b.jpg', 27, 120, '2026-12-12 18:38:51', NULL, 0, NULL, 2),
(31, 'Women\'s Shoulder Handbag', 'Faux leather shoulder bag with zip closure and inner compartments.', 1499.00, 'uploads/products/6b1d94bd53bb8.jpg', 27, 50, '2026-12-12 18:38:53', NULL, 0, NULL, 2),
(32, 'Analog Wrist Watch', 'Stainless steel analog watch with a leather strap, water resistant.', 1299.00, 'uploads/products/6b1d94bf7cd3e.jpg', 27, 70, '2026-12-12 18:38:55', NULL, 0, NULL, 2),
(33, 'Python Programming for Beginners', 'Step-by-step guide to Python basics with exercises and small projects.', 499.00, 'uploads/products/6b1d94c3d6856.jpg', 28, 80, '2026-12-12 18:38:59', NULL, 0, NULL, 3),
(34, 'Data Structures and Algorithms Made Simple', 'Arrays, linked lists, trees, graphs and sorting explained with practice problems.', 649.00, 'uploads/products/6b1d94c604233.jpg', 28, 60, '2026-12-12 18:39:02', NULL, 0, NULL, 3),
(35, 'Indian History: A Complete Overview', 'From the Indus Valley to modern India, written for students and general readers.', 399.00, 'uploads/products/6b1d94c82aa28.jpg', 28, 70, '2026-12-12 18:39:04', NULL, 0, NULL, 3),
(36, 'Spoken English Practice Book', 'Daily conversation practice, vocabulary and pronunciation tips.', 299.00, 'uploads/products/6b1d94ca5566c.jpg', 28, 100, '2026-12-12 18:39:06', NULL, 0, NULL, 3),
(37, 'Aptitude and Reasoning Workbook', 'Quantitative aptitude and logical reasoning questions with solutions for placement exams.', 549.00, 'uploads/products/6b1d94cc7bfd8.jpg', 28, 90, '2026-12-12 18:39:08', NULL, 0, NULL, 3),
(38, 'Children\'s Story Collection', 'Illustrated short stories with moral lessons for ages 5 to 10.', 349.00, 'uploads/products/6b1d94cea1b9a.jpg', 28, 110, '2026-12-12 18:39:10', NULL, 0, NULL, 3),
(39, 'A5 Ruled Notebooks (Pack of 5)', '200-page ruled notebooks with sturdy covers for school and office.', 250.00, 'uploads/products/6b1d94d0c9234.jpg', 28, 300, '2026-12-12 18:39:12', NULL, 0, NULL, 3),
(40, 'Blue Ball Pens (Pack of 20)', 'Smooth-writing ball pens for everyday use.', 150.00, 'uploads/products/6b1d94d2eae17.jpg', 28, 400, '2026-12-12 18:39:14', NULL, 0, NULL, 3),
(41, 'Non-Stick Frying Pan 26cm', 'Induction-friendly non-stick pan with a heat-resistant handle.', 899.00, 'uploads/products/6b1d94d749b98.jpg', 29, 60, '2026-12-12 18:39:19', NULL, 0, NULL, 4),
(42, 'Steel Water Bottle 1 Litre', 'Leak-proof, BPA-free stainless steel bottle that keeps drinks cold for 12 hours.', 499.00, 'uploads/products/6b1d94d96af88.jpg', 29, 150, '2026-12-12 18:39:21', NULL, 0, NULL, 4),
(43, 'Cotton Double Bedsheet Set', 'Double bedsheet with two pillow covers, 100% cotton, floral print.', 1199.00, 'uploads/products/6b1d94db8e7d8.jpg', 29, 50, '2026-12-12 18:39:23', NULL, 0, NULL, 4),
(44, 'LED Desk Lamp', 'Adjustable LED lamp with 3 brightness levels and USB charging.', 799.00, 'uploads/products/6b1d94ddb4907.jpg', 29, 70, '2026-12-12 18:39:25', NULL, 0, NULL, 4),
(45, 'Money Plant with Ceramic Pot', 'Easy-care indoor plant in a ceramic pot for home or office.', 349.00, 'uploads/products/6b1d94dfd99c7.jpg', 29, 40, '2026-12-12 18:39:27', NULL, 0, NULL, 4),
(46, 'Kitchen Storage Containers (Set of 6)', 'Airtight containers for grains, spices and snacks.', 699.00, 'uploads/products/6b1d94e20cda8.jpg', 29, 90, '2026-12-12 18:39:30', NULL, 0, NULL, 4),
(47, 'Electric Kettle 1.5 Litre', 'Stainless steel kettle with auto shut-off and boil-dry protection.', 1099.00, 'uploads/products/6b1d94e43c7b1.jpg', 29, 55, '2026-12-12 18:39:32', NULL, 0, NULL, 4),
(48, 'Silent Wall Clock 12 inch', 'Silent sweep wall clock with a wooden-finish frame.', 599.00, 'uploads/products/6b1d94e660897.jpg', 29, 65, '2026-12-12 18:39:34', NULL, 0, NULL, 4),
(49, 'Yoga Mat 6mm', 'Anti-slip, cushioned yoga mat with a carry strap.', 699.00, 'uploads/products/6b1d94eab6927.jpg', 30, 100, '2026-12-12 18:39:38', NULL, 0, NULL, 5),
(50, 'Adjustable Dumbbell Set 10kg', 'Pair of adjustable dumbbells with plates and spinlock collars.', 1799.00, 'uploads/products/6b1d94ecdefc5.jpg', 30, 40, '2026-12-12 18:39:40', NULL, 0, NULL, 5),
(51, 'Kashmir Willow Cricket Bat', 'Full-size Kashmir willow bat for tennis and leather ball practice.', 1299.00, 'uploads/products/6b1d94ef0e8dd.jpg', 30, 35, '2026-12-12 18:39:43', NULL, 0, NULL, 5),
(52, 'Football Size 5', 'Durable stitched football for training and matches.', 799.00, 'uploads/products/6b1d94f135bc5.jpg', 30, 60, '2026-12-12 18:39:45', NULL, 0, NULL, 5),
(53, 'Badminton Racket Set', 'Two lightweight aluminium rackets with 3 shuttlecocks and a cover.', 999.00, 'uploads/products/6b1d94f3563d3.jpg', 30, 50, '2026-12-12 18:39:47', NULL, 0, NULL, 5),
(54, 'Skipping Rope with Counter', 'Adjustable skipping rope with a digital jump counter.', 299.00, 'uploads/products/6b1d94f57992f.jpg', 30, 120, '2026-12-12 18:39:49', NULL, 0, NULL, 5),
(55, 'Resistance Bands Set', 'Five resistance levels for strength training and stretching.', 549.00, 'uploads/products/6b1d94f79aa0d.jpg', 30, 80, '2026-12-12 18:39:51', NULL, 0, NULL, 5),
(56, 'Sports Water Bottle 750ml', 'Squeeze bottle with flip cap for the gym and cycling.', 249.00, 'uploads/products/6b1d94f9c041e.jpg', 30, 200, '2026-12-12 18:39:53', NULL, 0, NULL, 5),
(57, 'Aloe Vera Face Wash 150ml', 'Gentle daily face wash with aloe vera for all skin types.', 249.00, 'uploads/products/6b1d94fe27f34.jpg', 31, 150, '2026-12-12 18:39:58', NULL, 0, NULL, 7),
(58, 'Herbal Shampoo 340ml', 'Mild herbal shampoo for soft, manageable hair.', 299.00, 'uploads/products/6b1d95004b163.jpg', 31, 120, '2026-12-12 18:40:00', NULL, 0, NULL, 7),
(59, 'Sunscreen SPF 50 (100g)', 'Broad-spectrum sunscreen lotion, non-greasy and water resistant.', 449.00, 'uploads/products/6b1d95026c132.jpg', 31, 90, '2026-12-12 18:40:02', NULL, 0, NULL, 7),
(60, 'Moisturising Body Lotion 400ml', 'Light body lotion for 24-hour moisture.', 399.00, 'uploads/products/6b1d95048ff58.jpg', 31, 100, '2026-12-12 18:40:04', NULL, 0, NULL, 7),
(61, 'Rechargeable Hair Trimmer', 'Cordless trimmer with 20 length settings and about 60 minutes of runtime.', 1299.00, 'uploads/products/6b1d9506b3464.jpg', 31, 45, '2026-12-12 18:40:06', NULL, 0, NULL, 7),
(62, 'Digital Bathroom Weighing Scale', 'Digital scale with a tempered glass top, up to 180 kg.', 999.00, 'uploads/products/6b1d9508d53b8.jpg', 31, 60, '2026-12-12 18:40:08', NULL, 0, NULL, 7),
(63, 'Home First Aid Kit', 'Compact kit with bandages, antiseptic, gauze, scissors and tape.', 599.00, 'uploads/products/6b1d950b05199.jpg', 31, 75, '2026-12-12 18:40:11', NULL, 0, NULL, 7),
(64, 'Hand Sanitizer 500ml (Pack of 2)', 'Alcohol-based hand sanitizer with a pump bottle.', 299.00, 'uploads/products/6b1d950d2c10d.jpg', 31, 140, '2026-12-12 18:40:13', NULL, 0, NULL, 7);

-- --------------------------------------------------------

--
-- Table structure for table `product_reviews`
--

CREATE TABLE `product_reviews` (
  `id` int(11) NOT NULL,
  `product_id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `rating` tinyint(3) UNSIGNED NOT NULL,
  `title` varchar(120) NOT NULL DEFAULT '',
  `body` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `supplier_profile`
--

CREATE TABLE `supplier_profile` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `company_name` varchar(255) DEFAULT NULL,
  `address` text DEFAULT NULL,
  `phone` varchar(20) DEFAULT NULL,
  `approval_status` enum('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  `reviewed_at` timestamp NULL DEFAULT NULL,
  `reviewed_by` int(11) DEFAULT NULL,
  `review_note` varchar(255) NOT NULL DEFAULT ''
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `supplier_profile`
--

INSERT INTO `supplier_profile` (`id`, `user_id`, `company_name`, `address`, `phone`, `approval_status`, `reviewed_at`, `reviewed_by`, `review_note`) VALUES
(3, 13, 'Effortless Supply', 'nqwlkndnalk', '09173142547', 'approved', NULL, NULL, 'Approved automatically (seller existed before approval was added)'),
(4, 8, 'demo Company', 'demo address', '4455667788', 'approved', NULL, NULL, 'Approved automatically (seller existed before approval was added)'),
(5, 14, 'God Life', 'heven', '9988776655', 'approved', NULL, NULL, 'Approved automatically (seller existed before approval was added)'),
(6, 15, 'harsh & sons', 'Anupam Socity Vibhag-1  B-33 jodhpur char rasta ,Ahmedabad', '09173142547', 'approved', NULL, NULL, 'Approved automatically (seller existed before approval was added)'),
(7, 18, 'Charbhuja Special', 'Sankhari', '5678493211', 'approved', NULL, NULL, 'Approved automatically (seller existed before approval was added)'),
(14, 25, 'Shinchan Creation', 'Tokito', '0099887766', 'approved', NULL, NULL, 'Approved automatically (seller existed before approval was added)'),
(15, 26, 'TechHub Electronics', 'Shop 12, CG Road, Ahmedabad, Gujarat', '9876500001', 'approved', NULL, NULL, 'Approved automatically (seller existed before approval was added)'),
(16, 27, 'UrbanStyle Fashion', 'Ground Floor, Law Garden, Ahmedabad, Gujarat', '9876500002', 'approved', NULL, NULL, 'Approved automatically (seller existed before approval was added)'),
(17, 28, 'PageTurn Books', 'Near Gujarat University, Navrangpura, Ahmedabad', '9876500003', 'approved', NULL, NULL, 'Approved automatically (seller existed before approval was added)'),
(18, 29, 'HomeNest Living', 'Satellite Road, Ahmedabad, Gujarat', '9876500004', 'approved', NULL, NULL, 'Approved automatically (seller existed before approval was added)'),
(19, 30, 'FitZone Sports', 'Vastrapur Lake Road, Ahmedabad, Gujarat', '9876500005', 'approved', NULL, NULL, 'Approved automatically (seller existed before approval was added)'),
(20, 31, 'GlowCare Health', 'Maninagar, Ahmedabad, Gujarat', '9876500006', 'approved', NULL, NULL, 'Approved automatically (seller existed before approval was added)');

-- --------------------------------------------------------

--
-- Table structure for table `users`
--

CREATE TABLE `users` (
  `id` int(11) NOT NULL,
  `name` varchar(255) NOT NULL,
  `email` varchar(255) DEFAULT NULL,
  `username` varchar(100) NOT NULL,
  `password` varchar(255) NOT NULL,
  `role` enum('admin','supplier','buyer') NOT NULL,
  `status` enum('active','blocked','inactive') DEFAULT 'active',
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `deleted_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `users`
--

INSERT INTO `users` (`id`, `name`, `email`, `username`, `password`, `role`, `status`, `created_at`, `deleted_at`) VALUES
(1, '', 'admin@admin.com', 'admin', '$2y$10$dRyXVFwCTWna6MsgbGqXC.Oe4vtFHaq0Sc/HmhsNFUqNcXS9f8ADi', 'admin', 'active', '2025-09-23 03:26:44', NULL),
(7, 'Dhruv Joshi', 'dhruv@gmail.com', 'dhruv joshi', '$2y$10$LeGJp7.5zQvNha0WGxrUq.ykv6q8S1jWHZRc5FsFeOPaXTv86/jmu', 'buyer', 'inactive', '2025-09-23 16:15:33', '2025-11-19 10:45:24'),
(8, 'Doremon', 'demo@gmail.com', 'demo', '$2y$10$AVn7pLzaMFwzV93qV//AGe2s8UOM4Fv/JacdSZXZ7xz..6yN.Q7eW', 'supplier', 'active', '2025-09-23 16:24:39', NULL),
(9, 'Yogita Gandhi', 'yogitagandhi@gmail.com', 'Yogita Gandhi', '$2y$10$hz1fe7RGMjGs14RVtyFc5eUk62xDdlYVzvABfvWiDbzwMj81WHTE.', 'buyer', 'active', '2025-09-24 15:19:55', NULL),
(11, '', 'saad@gmail.com', 'Saad', '$2y$10$vD5l5uwuoSPYQLKlibHO8uTUmgDT2sLmH/2DaKtvdfhla4s.oiKaC', 'buyer', 'active', '2025-09-26 03:59:42', NULL),
(13, 'John', 'vrajgandhi06@gmail.com', 'John', '$2y$10$id1PamQLmZAN8ncY9ydoOORBWJXC4ntdoPBlsf8WLN43ZeX9Aac/m', 'supplier', 'active', '2025-09-29 13:53:22', NULL),
(14, 'God Life', 'godlife123@gmail.com', 'God Life', '$2y$10$5dlFLYkj8gPCGuBU7K4yieOSf1WldQksZoQuLzfFeJbWS7WokFZQW', 'supplier', 'active', '2025-09-29 18:15:52', NULL),
(15, 'Harsh', 'harsh123@gmail.com', 'Harsh', '$2y$10$zWWbhQOPhn4FVgAb1bmk.OmpOMulHZ/ZrUWJaWueoMt65RAMyOz6.', 'supplier', 'active', '2025-09-29 19:19:33', NULL),
(17, 'umesh gandhi', 'ukgandhi999@gmail.com', 'umesh gandhi', '$2y$10$mxbVOoAqpQPpeL46STl2ZOAWWEZcy4ZjptBYX6ZOzT.NxbMbLEJ/O', 'buyer', 'active', '2025-11-10 15:51:26', NULL),
(18, 'Charbhuja', 'charbhuja2@gmail.com', 'Charbhuja', '$2y$10$AL8ZAU.CbFtXbTZm0LrSyORwzcKVf89Vc.8pClXFJnsYowD3dUKXi', 'supplier', 'active', '2025-11-15 07:33:09', NULL),
(25, 'Shinchan', 'khyatigandhi333@gmail.com', 'Shinchan', '$2y$10$.ACgKDVPeqL.YYjep0VNtuAieLHq4FQ1SNUT7OSpF9a/dXqipOLS6', 'supplier', 'inactive', '2025-11-21 18:17:20', '2025-11-21 18:17:46'),
(26, 'techhub', 'techhub@example.com', 'techhub', '$2y$10$OnrpPKGu6lIcIDXpJ5mPhONSPK73OyJJOL72Q9KOqSLL8.6Y1tGHa', 'supplier', 'active', '2026-12-12 18:38:18', NULL),
(27, 'urbanstyle', 'urbanstyle@example.com', 'urbanstyle', '$2y$10$Uth4WCsFmdqBfQ.xTOm/huFwm8sLqO/9K6pRnqp7tDQFB7cfCSD.m', 'supplier', 'active', '2026-12-12 18:38:38', NULL),
(28, 'pageturn', 'pageturn@example.com', 'pageturn', '$2y$10$gTm.peNS1WT8GODjv2UbJuX3rg7To79UTk2yEgiY81ujUB93Omnwy', 'supplier', 'active', '2026-12-12 18:38:57', NULL),
(29, 'homenest', 'homenest@example.com', 'homenest', '$2y$10$oaTLKP3UmJ.jaUNPUDm3A..mtUUBBUAoB0agr3.sQ3elOtaMz91j2', 'supplier', 'active', '2026-12-12 18:39:17', NULL),
(30, 'fitzone', 'fitzone@example.com', 'fitzone', '$2y$10$ywBPZPfp2IQILj9uXQ4aq.FPE76/hEB8guqkpIpWZCWGva.gQpX1O', 'supplier', 'active', '2026-12-12 18:39:36', NULL),
(31, 'glowcare', 'glowcare@example.com', 'glowcare', '$2y$10$2qr2LLTYo/PIsc9XaiOLTOFGGPS0gVdd9koFDfUAgX7eDeZBG7CAm', 'supplier', 'active', '2026-12-12 18:39:56', NULL);

-- --------------------------------------------------------

--
-- Table structure for table `wishlist`
--

CREATE TABLE `wishlist` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `product_id` int(11) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Indexes for dumped tables
--

--
-- Indexes for table `activity_log`
--
ALTER TABLE `activity_log`
  ADD PRIMARY KEY (`id`),
  ADD KEY `activity_created` (`created_at`),
  ADD KEY `activity_action` (`action`,`created_at`),
  ADD KEY `activity_actor` (`actor_id`,`created_at`),
  ADD KEY `activity_target` (`target_type`,`target_id`);

--
-- Indexes for table `buyer_profile`
--
ALTER TABLE `buyer_profile`
  ADD PRIMARY KEY (`id`),
  ADD KEY `user_id` (`user_id`);

--
-- Indexes for table `cart`
--
ALTER TABLE `cart`
  ADD PRIMARY KEY (`id`),
  ADD KEY `user_id` (`user_id`),
  ADD KEY `product_id` (`product_id`);

--
-- Indexes for table `categories`
--
ALTER TABLE `categories`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `name` (`name`);

--
-- Indexes for table `email_log`
--
ALTER TABLE `email_log`
  ADD PRIMARY KEY (`id`),
  ADD KEY `email_created` (`created_at`),
  ADD KEY `email_status` (`status`,`created_at`),
  ADD KEY `email_template` (`template`,`created_at`),
  ADD KEY `email_to` (`to_email`),
  ADD KEY `email_related` (`related_type`,`related_id`);
--
-- Indexes for table `orders`
--
ALTER TABLE `orders`
  ADD PRIMARY KEY (`id`),
  ADD KEY `user_id` (`user_id`);

--
-- Indexes for table `order_items`
--
ALTER TABLE `order_items`
  ADD PRIMARY KEY (`id`),
  ADD KEY `order_id` (`order_id`),
  ADD KEY `product_id` (`product_id`);

--
-- Indexes for table `order_status_history`
--
ALTER TABLE `order_status_history`
  ADD PRIMARY KEY (`id`),
  ADD KEY `history_order` (`order_id`,`created_at`),
  ADD KEY `history_user` (`changed_by`);

--
-- Indexes for table `products`
--
ALTER TABLE `products`
  ADD PRIMARY KEY (`id`),
  ADD KEY `supplier_id` (`supplier_id`),
  ADD KEY `category_id` (`category_id`);

--
-- Indexes for table `product_reviews`
--
ALTER TABLE `product_reviews`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `review_product_user` (`product_id`,`user_id`),
  ADD KEY `review_user` (`user_id`);

--
-- Indexes for table `supplier_profile`
--
ALTER TABLE `supplier_profile`
  ADD PRIMARY KEY (`id`),
  ADD KEY `user_id` (`user_id`),
  ADD KEY `supplier_profile_approval` (`user_id`,`approval_status`);

--
-- Indexes for table `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_email` (`email`);

--
-- Indexes for table `wishlist`
--
ALTER TABLE `wishlist`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `wishlist_user_product` (`user_id`,`product_id`),
  ADD KEY `wishlist_product` (`product_id`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `activity_log`
--
ALTER TABLE `activity_log`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `buyer_profile`
--
ALTER TABLE `buyer_profile`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=6;

--
-- AUTO_INCREMENT for table `cart`
--
ALTER TABLE `cart`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=10;

--
-- AUTO_INCREMENT for table `categories`
--
ALTER TABLE `categories`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=9;

--
-- AUTO_INCREMENT for table `email_log`
--
ALTER TABLE `email_log`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;
--
-- AUTO_INCREMENT for table `orders`
--
ALTER TABLE `orders`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=7;

--
-- AUTO_INCREMENT for table `order_items`
--
ALTER TABLE `order_items`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=8;

--
-- AUTO_INCREMENT for table `order_status_history`
--
ALTER TABLE `order_status_history`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=6;

--
-- AUTO_INCREMENT for table `products`
--
ALTER TABLE `products`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=65;

--
-- AUTO_INCREMENT for table `product_reviews`
--
ALTER TABLE `product_reviews`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `supplier_profile`
--
ALTER TABLE `supplier_profile`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=21;

--
-- AUTO_INCREMENT for table `users`
--
ALTER TABLE `users`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=32;

--
-- AUTO_INCREMENT for table `wishlist`
--
ALTER TABLE `wishlist`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `buyer_profile`
--
ALTER TABLE `buyer_profile`
  ADD CONSTRAINT `buyer_profile_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `cart`
--
ALTER TABLE `cart`
  ADD CONSTRAINT `cart_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `cart_ibfk_2` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `orders`
--
ALTER TABLE `orders`
  ADD CONSTRAINT `orders_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `order_items`
--
ALTER TABLE `order_items`
  ADD CONSTRAINT `order_items_ibfk_1` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `order_items_ibfk_2` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `order_status_history`
--
ALTER TABLE `order_status_history`
  ADD CONSTRAINT `history_order_fk` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `history_user_fk` FOREIGN KEY (`changed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `products`
--
ALTER TABLE `products`
  ADD CONSTRAINT `products_category_fk` FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `products_ibfk_1` FOREIGN KEY (`supplier_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `product_reviews`
--
ALTER TABLE `product_reviews`
  ADD CONSTRAINT `review_product_fk` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `review_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `supplier_profile`
--
ALTER TABLE `supplier_profile`
  ADD CONSTRAINT `supplier_profile_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `wishlist`
--
ALTER TABLE `wishlist`
  ADD CONSTRAINT `wishlist_product_fk` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `wishlist_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
