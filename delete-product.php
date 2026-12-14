<?php
// A supplier removes one of their products from the shop.
// This is a "soft delete": the row stays (is_deleted = 1), so past orders keep their items and
// prices, and an admin can restore it from Manage Products. The photo is kept for the same reason.
session_start();
require_once 'config/database.php';

// Check if user is logged in and is a supplier
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'supplier') {
    header('Location: login.php');
    exit();
}

$product_id = isset($_GET['id']) ? intval($_GET['id']) : 0;

if ($product_id <= 0) {
    header('Location: product-list.php');
    exit();
}

try {
    $stmt = $pdo->prepare("UPDATE products SET is_deleted = 1, deleted_at = NOW()
                           WHERE id = ? AND supplier_id = ? AND COALESCE(is_deleted, 0) = 0");
    $stmt->execute([$product_id, $_SESSION['user_id']]);

    if ($stmt->rowCount() === 0) {
        header('Location: product-list.php?error=Product not found');
        exit();
    }

    // Nobody can buy it any more, so take it out of every shopper's cart
    $pdo->prepare("DELETE FROM cart WHERE product_id = ?")->execute([$product_id]);

    header('Location: product-list.php?success=' . urlencode('Product removed from your shop. Past orders still show it, and an admin can restore it if needed.'));
    exit();

} catch (PDOException $e) {
    error_log('Delete product failed: ' . $e->getMessage());
    header('Location: product-list.php?error=Failed to delete product');
    exit();
}
