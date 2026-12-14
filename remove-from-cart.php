<?php
/**
 * Remove one line from the buyer's cart.
 * POST cart_id, csrf_token. (A plain link can't delete anything any more:
 * a GET request just shows the cart.)
 */
session_start();
require_once 'config/database.php';
require_once 'includes/csrf.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'buyer') {
    header('Location: login.php');
    exit();
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: cart.php');
    exit();
}
if (!csrf_valid()) {
    header('Location: cart.php?' . http_build_query(['error' => 'Your session expired. Please try again.']));
    exit();
}

$cart_id = isset($_POST['cart_id']) && is_scalar($_POST['cart_id']) ? (int) $_POST['cart_id'] : 0;

try {
    $stmt = $pdo->prepare('SELECT p.name FROM cart c JOIN products p ON p.id = c.product_id WHERE c.id = ? AND c.user_id = ?');
    $stmt->execute([$cart_id, (int) $_SESSION['user_id']]);
    $name = $stmt->fetchColumn();
    if ($name === false) {
        header('Location: cart.php?' . http_build_query(['error' => 'That item is no longer in your cart.']));
        exit();
    }
    $pdo->prepare('DELETE FROM cart WHERE id = ? AND user_id = ?')->execute([$cart_id, (int) $_SESSION['user_id']]);
    header('Location: cart.php?' . http_build_query(['success' => $name . ' removed from your cart.']));
    exit();
} catch (PDOException $e) {
    error_log('remove-from-cart: ' . $e->getMessage());
    header('Location: cart.php?' . http_build_query(['error' => 'We could not remove the item. Please try again.']));
    exit();
}
