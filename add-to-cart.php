<?php
// Add a product to the signed-in buyer's cart, then send them back to the page they were on.
// Guests: the product is remembered in the session, they are asked to sign in (or register),
// and it is added to their cart straight after (see store_take_pending_cart()).
//
// js/store.js sends the same form with fetch() and the header "X-Requested-With: XMLHttpRequest".
// Then the answer is JSON instead of a redirect, so the page does not reload:
//   { ok, message, cart_count, in_cart, available, product: { id, name, price, price_text, image } }
//   guests get 401 with { ok: false, login: "login.php?..." } and the script opens that page.
// A normal form post (JavaScript off) works exactly as before.
session_start();
require_once 'config/database.php';
require_once 'includes/store.php';

$ajax = strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest';

/** Send a JSON answer (only for fetch() requests) and stop. */
function cart_json(array $data, $http = 200)
{
    http_response_code($http);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit();
}

/** Total number of items in a buyer's cart (for the header badge). */
function cart_count(PDO $pdo, $user_id)
{
    $stmt = $pdo->prepare('SELECT COALESCE(SUM(quantity), 0) FROM cart WHERE user_id = ?');
    $stmt->execute([(int) $user_id]);
    return (int) $stmt->fetchColumn();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    if ($ajax) {
        cart_json(['ok' => false, 'message' => 'Please use the Add to cart button.'], 405);
    }
    header('Location: product-list.php');
    exit();
}

// Security: the Add to cart / Buy now forms carry this session's CSRF token, so another website
// cannot fill a shopper's cart (or start a "Buy now") behind their back.
if (!csrf_valid()) {
    $msg = 'Your session expired. Please refresh the page and try again.';
    if ($ajax) {
        cart_json(['ok' => false, 'message' => $msg], 403);
    }
    header('Location: product-list.php?error=' . urlencode($msg));
    exit();
}

$product_id = (isset($_POST['product_id']) && is_scalar($_POST['product_id'])) ? (int) $_POST['product_id'] : 0;
$quantity = (isset($_POST['quantity']) && is_scalar($_POST['quantity'])) ? (int) $_POST['quantity'] : 1;
$return = store_safe_return(isset($_POST['return']) && is_string($_POST['return']) ? $_POST['return'] : '');
$buy_now = !empty($_POST['buy_now']);
$back = $return ?? 'product-list.php';

if ($product_id <= 0 || $quantity <= 0) {
    if ($ajax) {
        cart_json(['ok' => false, 'message' => 'Invalid product or quantity'], 400);
    }
    header('Location: ' . store_url_with($back, 'error', 'Invalid product or quantity'));
    exit();
}

// Guest: keep the item and ask them to sign in
if (!isset($_SESSION['user_id'])) {
    $_SESSION['pending_cart'] = ['product_id' => $product_id, 'quantity' => min(99, $quantity)];
    $login = 'login.php?redirect=cart.php&notice=' . urlencode('Sign in to finish adding this item to your cart. New here? Create a free buyer account and it will be added for you.');
    if ($ajax) {
        cart_json(['ok' => false, 'message' => 'Please sign in to add items to your cart.', 'login' => $login], 401);
    }
    header('Location: ' . $login);
    exit();
}

if (($_SESSION['role'] ?? '') !== 'buyer') {
    if ($ajax) {
        cart_json(['ok' => false, 'message' => 'Only buyer accounts can add items to a cart.'], 403);
    }
    header('Location: ' . store_url_with($back, 'error', 'Only buyer accounts can add items to a cart.'));
    exit();
}

$user_id = (int) $_SESSION['user_id'];
$failed = false;
try {
    [$ok, $message] = store_add_to_cart($pdo, $user_id, $product_id, $quantity);
} catch (PDOException $e) {
    error_log('Add to cart failed: ' . $e->getMessage());
    [$ok, $message] = [false, 'Failed to add item to cart. Please try again.'];
    $failed = true;
}

if ($ajax) {
    $data = ['ok' => (bool) $ok, 'message' => $message];
    try {
        $data['cart_count'] = cart_count($pdo, $user_id);
        $stmt = $pdo->prepare('SELECT id, name, price, image, stock_quantity FROM products WHERE id = ?');
        $stmt->execute([$product_id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $stmt = $pdo->prepare('SELECT COALESCE(SUM(quantity), 0) FROM cart WHERE user_id = ? AND product_id = ?');
            $stmt->execute([$user_id, $product_id]);
            $in_cart = (int) $stmt->fetchColumn();
            $data['in_cart'] = $in_cart;
            $data['available'] = max(0, (int) $row['stock_quantity'] - $in_cart); // how many more can still be added
            $data['product'] = [
                'id' => (int) $row['id'],
                'name' => $row['name'],
                'price' => (float) $row['price'],
                'price_text' => store_money($row['price']),
                'image' => store_image($row['image'], true),
            ];
        }
    } catch (PDOException $e) {
        error_log('Add to cart (summary) failed: ' . $e->getMessage());
    }
    if ($ok && $buy_now) {
        $data['redirect'] = 'cart.php?success=' . urlencode($message);
    }
    cart_json($data, $ok ? 200 : ($failed ? 500 : 409));
}

if ($ok && ($buy_now || $return === null)) {
    header('Location: cart.php?success=' . urlencode($message));
} elseif ($ok) {
    header('Location: ' . store_url_with($return, 'added', '1'));
} else {
    header('Location: ' . store_url_with($back, 'error', $message));
}
exit();
