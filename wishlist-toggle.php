<?php
/**
 * Save a product to the buyer's wishlist, or remove it.
 *
 * POST fields:
 *   product_id    the product
 *   action        toggle (default) | add | remove
 *   return        page to go back to (only our own shop pages are accepted)
 *   move_cart_id  optional: the cart's "Save for later" button; that cart line is removed once saved
 *   csrf_token    form protection
 *
 * The heart buttons call this with fetch() and get JSON back; without JavaScript the
 * form posts normally and the buyer is sent back to the page with a message.
 */
session_start();
require_once 'config/database.php';
require_once 'includes/store.php';

$ajax = strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest';
$return = store_safe_return($_POST['return'] ?? '') ?? 'wishlist.php';

/** Answer with JSON (heart button) or a redirect with a message (normal form post), then stop. */
function wish_reply($ok, $message, array $extra, $return, $ajax, $http = 200)
{
    if ($ajax) {
        http_response_code($http);
        header('Content-Type: application/json');
        echo json_encode(['ok' => $ok, 'message' => $message] + $extra);
    } else {
        header('Location: ' . store_url_with($return, $ok ? 'success' : 'error', $message));
    }
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: wishlist.php');
    exit();
}

// Guests: sign in first, then come back to the same page
if (!isset($_SESSION['user_id'])) {
    $login = 'login.php?' . http_build_query(['redirect' => $return, 'notice' => 'Sign in to save items to your wishlist.']);
    if ($ajax) {
        wish_reply(false, 'Please sign in first.', ['login' => $login], $return, true, 401);
    }
    header('Location: ' . $login);
    exit();
}
if (($_SESSION['role'] ?? '') !== 'buyer') {
    wish_reply(false, 'Only buyer accounts have a wishlist.', [], $return, $ajax, 403);
}
if (!csrf_valid()) {
    wish_reply(false, 'Your session expired. Please try again.', [], $return, $ajax, 403);
}

$user_id = (int) $_SESSION['user_id'];
$product_id = isset($_POST['product_id']) && is_scalar($_POST['product_id']) ? (int) $_POST['product_id'] : 0;
$action = in_array($_POST['action'] ?? 'toggle', ['toggle', 'add', 'remove'], true) ? ($_POST['action'] ?? 'toggle') : 'toggle';
$move_cart_id = isset($_POST['move_cart_id']) && is_scalar($_POST['move_cart_id']) ? (int) $_POST['move_cart_id'] : 0;

if ($product_id <= 0) {
    wish_reply(false, 'Product not found.', [], $return, $ajax, 400);
}

try {
    $stmt = $pdo->prepare('SELECT name, COALESCE(is_deleted, 0) AS is_deleted FROM products WHERE id = ?');
    $stmt->execute([$product_id]);
    $product = $stmt->fetch(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare('SELECT id FROM wishlist WHERE user_id = ? AND product_id = ?');
    $stmt->execute([$user_id, $product_id]);
    $saved_now = (bool) $stmt->fetchColumn();

    if ($action === 'toggle') {
        $action = $saved_now ? 'remove' : 'add';
    }

    if ($action === 'add') {
        if (!$product || (int) $product['is_deleted'] === 1) {
            wish_reply(false, 'Sorry, this product is no longer available.', [], $return, $ajax, 404);
        }
        if (!$saved_now) {
            $pdo->prepare('INSERT IGNORE INTO wishlist (user_id, product_id) VALUES (?, ?)')->execute([$user_id, $product_id]);
        }
        $message = $product['name'] . ' saved to your wishlist.';
        if ($move_cart_id > 0) {
            $del = $pdo->prepare('DELETE FROM cart WHERE id = ? AND user_id = ? AND product_id = ?');
            $del->execute([$move_cart_id, $user_id, $product_id]);
            if ($del->rowCount() > 0) {
                $message = $product['name'] . ' moved to your wishlist.';
            }
        }
        $saved = true;
    } else {
        $pdo->prepare('DELETE FROM wishlist WHERE user_id = ? AND product_id = ?')->execute([$user_id, $product_id]);
        $message = ($product['name'] ?? 'The item') . ' removed from your wishlist.';
        $saved = false;
    }

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM wishlist WHERE user_id = ?');
    $stmt->execute([$user_id]);
    wish_reply(true, $message, ['saved' => $saved, 'count' => (int) $stmt->fetchColumn()], $return, $ajax);
} catch (PDOException $e) {
    error_log('wishlist-toggle: ' . $e->getMessage());
    wish_reply(false, 'We could not update your wishlist. Please try again.', [], $return, $ajax, 500);
}
