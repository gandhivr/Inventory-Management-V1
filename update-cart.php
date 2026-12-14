<?php
/**
 * Change the quantity of one cart line (buyers).
 * POST cart_id, quantity, csrf_token.
 * - 0 or less removes the line.
 * - More than the stock is lowered to the stock, with a message saying so.
 * - At most 99 of one product per order.
 */
session_start();
require_once 'config/database.php';
require_once 'includes/csrf.php';
require_once 'includes/store.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'buyer') {
    header('Location: login.php');
    exit();
}

/** Back to the cart with a message. */
function cart_back($ok, $message)
{
    header('Location: cart.php?' . http_build_query([$ok ? 'success' : 'error' => $message]));
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: cart.php');
    exit();
}
if (!csrf_valid()) {
    cart_back(false, 'Your session expired. Please try again.');
}

$user_id = (int) $_SESSION['user_id'];
$cart_id = isset($_POST['cart_id']) && is_scalar($_POST['cart_id']) ? (int) $_POST['cart_id'] : 0;
$quantity = isset($_POST['quantity']) && is_scalar($_POST['quantity']) ? (int) $_POST['quantity'] : -1;

if ($cart_id <= 0 || $quantity < 0) {
    cart_back(false, 'Please enter a valid quantity.');
}

try {
    // The line must belong to this buyer; also read the product's stock and whether it is still for sale
    $stmt = $pdo->prepare("SELECT c.id, p.name, COALESCE(p.stock_quantity, 0) AS stock_quantity,
                                  (CASE WHEN " . STORE_VISIBLE_SQL . " THEN 1 ELSE 0 END) AS for_sale
                           FROM cart c
                           JOIN products p ON p.id = c.product_id
                           JOIN users u ON u.id = p.supplier_id
                           WHERE c.id = ? AND c.user_id = ?");
    $stmt->execute([$cart_id, $user_id]);
    $line = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$line) {
        cart_back(false, 'That item is no longer in your cart.');
    }

    if ($quantity === 0) {
        $pdo->prepare('DELETE FROM cart WHERE id = ? AND user_id = ?')->execute([$cart_id, $user_id]);
        cart_back(true, $line['name'] . ' removed from your cart.');
    }
    if ((int) $line['for_sale'] !== 1) { // removed, hidden, seller inactive or not approved
        cart_back(false, $line['name'] . ' is no longer available. Please remove it.');
    }

    $stock = (int) $line['stock_quantity'];
    if ($stock <= 0) {
        cart_back(false, $line['name'] . ' is sold out. Please remove it or save it for later.');
    }

    $message = 'Quantity updated.';
    $new_qty = min($quantity, 99);
    if ($new_qty > $stock) {
        $new_qty = $stock;
        $message = "Only $stock of " . $line['name'] . " in stock, so the quantity was set to $stock.";
    }
    $pdo->prepare('UPDATE cart SET quantity = ? WHERE id = ? AND user_id = ?')->execute([$new_qty, $cart_id, $user_id]);
    cart_back(true, $message);
} catch (PDOException $e) {
    error_log('update-cart: ' . $e->getMessage());
    cart_back(false, 'We could not update your cart. Please try again.');
}
