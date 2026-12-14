<?php
/**
 * Buyer dashboard ("My account" home)
 * - Delivery address reminder (or the saved address with an Edit link)
 * - Tiles: orders, active orders, wishlist, cart
 * - Recent orders with their status, the cart, items waiting for a review
 * - "Recommended for you": products from the categories the buyer ordered or saved
 */
session_start();
require_once 'config/database.php';
require_once 'includes/address-helpers.php';
require_once 'includes/store.php';
require_once 'includes/orders.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'buyer') {
    header('Location: login.php');
    exit();
}

$user_id = (int) $_SESSION['user_id'];
$role = 'buyer';
store_wishlist_ids($pdo, $user_id);

$first_name = (string) ($_SESSION['username'] ?? 'there');
$buyer_profile = ['address' => '', 'phone' => ''];
$stats = ['orders' => 0, 'active' => 0, 'wishlist' => 0, 'cart' => 0, 'spent' => 0.0];
$recent_orders = [];
$cart_lines = [];
$to_review = [];
$recommended = [];

try {
    $stmt = $pdo->prepare('SELECT name, username FROM users WHERE id = ?');
    $stmt->execute([$user_id]);
    $me = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($me) {
        $parts = preg_split('/\s+/', trim((string) $me['name']), -1, PREG_SPLIT_NO_EMPTY);
        $first_name = $parts ? $parts[0] : $me['username'];
    }
    $buyer_profile = getBuyerProfile($pdo, $user_id);

    $stmt = $pdo->prepare("SELECT COUNT(*) AS orders,
                                  COALESCE(SUM(status IN ('pending', 'processing', 'shipped') OR status IS NULL OR status = ''), 0) AS active,
                                  COALESCE(SUM(CASE WHEN status = 'completed' THEN total_amount END), 0) AS spent
                           FROM orders WHERE user_id = ?");
    $stmt->execute([$user_id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $stats['orders'] = (int) $row['orders'];
    $stats['active'] = (int) $row['active'];
    $stats['spent'] = (float) $row['spent'];

    try {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM wishlist WHERE user_id = ?');
        $stmt->execute([$user_id]);
        $stats['wishlist'] = (int) $stmt->fetchColumn();
    } catch (PDOException $e) {
        $stats['wishlist'] = 0;
    }

    $cart_all = order_cart_items($pdo, $user_id);
    $stats['cart'] = array_sum(array_map('intval', array_column($cart_all, 'quantity')));
    $cart_lines = array_slice($cart_all, 0, 4);
    $cart_total = 0.0;
    $cart_problem = false;
    foreach ($cart_all as $it) {
        $cart_total += $it['problem'] === null ? $it['line_total'] : 0;
        $cart_problem = $cart_problem || $it['problem'] !== null;
    }

    $stmt = $pdo->prepare("SELECT o.id, o.total_amount, o.status, o.created_at,
                                  (SELECT COALESCE(SUM(oi.quantity), 0) FROM order_items oi WHERE oi.order_id = o.id) AS units,
                                  (SELECT p.image FROM order_items oi JOIN products p ON p.id = oi.product_id
                                   WHERE oi.order_id = o.id ORDER BY oi.id LIMIT 1) AS image
                           FROM orders o WHERE o.user_id = ?
                           ORDER BY o.created_at DESC, o.id DESC LIMIT 5");
    $stmt->execute([$user_id]);
    $recent_orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Delivered products the buyer hasn't reviewed yet
    try {
        $stmt = $pdo->prepare("SELECT p.id, p.name, p.image, MAX(o.created_at) AS bought
                               FROM orders o
                               JOIN order_items oi ON oi.order_id = o.id
                               JOIN products p ON p.id = oi.product_id
                               WHERE o.user_id = ? AND o.status = 'completed' AND COALESCE(p.is_deleted, 0) = 0
                                 AND NOT EXISTS (SELECT 1 FROM product_reviews r WHERE r.user_id = o.user_id AND r.product_id = p.id)
                               GROUP BY p.id, p.name, p.image
                               ORDER BY bought DESC LIMIT 4");
        $stmt->execute([$user_id]);
        $to_review = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        $to_review = [];
    }

    // Recommended: same categories as what the buyer ordered or saved, not already bought
    $stmt = $pdo->prepare("SELECT DISTINCT p.category_id FROM products p
                           WHERE p.category_id IS NOT NULL AND (
                               p.id IN (SELECT oi.product_id FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE o.user_id = ?)
                               OR p.id IN (SELECT w.product_id FROM wishlist w WHERE w.user_id = ?))");
    $stmt->execute([$user_id, $user_id]);
    $cats = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    $where = STORE_VISIBLE_SQL . ' AND p.stock_quantity > 0
              AND p.id NOT IN (SELECT oi.product_id FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE o.user_id = ' . $user_id . ')';
    if ($cats) {
        $recommended = $pdo->query(store_product_sql() . " WHERE $where AND p.category_id IN (" . implode(',', $cats) . ")
                                   ORDER BY review_count DESC, p.created_at DESC, p.id DESC LIMIT 4")->fetchAll(PDO::FETCH_ASSOC);
    }
    if (count($recommended) < 4) {
        $have = array_map('intval', array_column($recommended, 'id'));
        $more = $pdo->query(store_product_sql() . " WHERE $where" . ($have ? ' AND p.id NOT IN (' . implode(',', $have) . ')' : '') . "
                            ORDER BY p.created_at DESC, p.id DESC LIMIT " . (4 - count($recommended)))->fetchAll(PDO::FETCH_ASSOC);
        $recommended = array_merge($recommended, $more);
    }
} catch (PDOException $e) {
    error_log('buyer-dashboard: ' . $e->getMessage());
}

$footer_categories = store_categories($pdo);
$has_address = ($buyer_profile['address'] !== '' && $buyer_profile['phone'] !== '');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My account - ProStock</title>
    <?php store_head_assets(); ?>
</head>
<body class="st-page">
    <a class="st-skip" href="#main">Skip to content</a>
    <?php include 'includes/navbar.php'; ?>

    <main id="main" class="st-main">
        <div class="st-container">
            <div class="st-page-head">
                <div>
                    <h1>Hi, <?php echo store_e($first_name); ?></h1>
                    <p>Your orders, saved products and cart in one place<?php if ($stats['spent'] > 0): ?> &middot; <?php echo store_money($stats['spent']); ?> spent on delivered orders<?php endif; ?></p>
                </div>
                <a href="product-list.php" class="st-btn st-btn-primary"><i class="fas fa-store"></i> Shop now</a>
            </div>

            <?php store_flash(); ?>

            <?php if (!$has_address): ?>
                <div class="st-alert st-alert-warn">
                    <i class="fas fa-location-dot"></i>
                    <span><strong>Add your delivery address.</strong> Save your address and phone number once and checkout fills them in for you.</span>
                    <a href="buyer-profile.php" class="st-alert-link">Add address <i class="fas fa-arrow-right"></i></a>
                </div>
            <?php else: ?>
                <div class="st-alert st-alert-success">
                    <i class="fas fa-location-dot"></i>
                    <span><strong>Delivering to:</strong> <?php echo store_e(preg_replace('/\s+/', ' ', $buyer_profile['address'])); ?> &middot; <?php echo store_e($buyer_profile['phone']); ?></span>
                    <a href="buyer-profile.php" class="st-alert-link">Edit <i class="fas fa-pen"></i></a>
                </div>
            <?php endif; ?>

            <div class="bd-stats">
                <a class="bd-stat" href="buyer-orders.php"><i class="fas fa-receipt tone-1"></i><div><strong><?php echo $stats['orders']; ?></strong><span>Orders</span></div></a>
                <a class="bd-stat" href="buyer-orders.php?tab=active"><i class="fas fa-truck-fast tone-3"></i><div><strong><?php echo $stats['active']; ?></strong><span>Active orders</span></div></a>
                <a class="bd-stat" href="wishlist.php"><i class="fas fa-heart tone-2"></i><div><strong><?php echo $stats['wishlist']; ?></strong><span>Saved</span></div></a>
                <a class="bd-stat" href="cart.php"><i class="fas fa-cart-shopping tone-4"></i><div><strong><?php echo $stats['cart']; ?></strong><span>In cart</span></div></a>
            </div>

            <div class="bd-grid">
                <section class="st-card" aria-labelledby="recentTitle">
                    <h2 id="recentTitle"><i class="fas fa-receipt"></i> Recent orders</h2>
                    <?php if (!$recent_orders): ?>
                        <p class="bd-empty">No orders yet. When you order, you can follow every step here.</p>
                        <a href="product-list.php" class="st-btn st-btn-outline st-btn-sm">Start shopping</a>
                    <?php else: ?>
                        <?php foreach ($recent_orders as $o): $img = store_image($o['image'], true); ?>
                            <div class="bd-order">
                                <span class="od-thumb"><?php if ($img): ?><img src="<?php echo store_e($img); ?>" alt="" loading="lazy" width="480" height="360"><?php else: ?><i class="fas fa-box-open"></i><?php endif; ?></span>
                                <div class="bd-order-main">
                                    <strong><a href="order-details.php?id=<?php echo (int) $o['id']; ?>" style="color:inherit;text-decoration:none">Order #<?php echo (int) $o['id']; ?></a></strong>
                                    <small><?php echo date('j M Y', strtotime($o['created_at'])); ?> &middot; <?php echo (int) $o['units']; ?> <?php echo (int) $o['units'] === 1 ? 'item' : 'items'; ?></small>
                                </div>
                                <?php echo order_status_badge($o['status'] ?: 'pending'); ?>
                                <span class="bd-order-amt"><?php echo store_money($o['total_amount']); ?></span>
                            </div>
                        <?php endforeach; ?>
                        <a href="buyer-orders.php" class="st-more" style="display:inline-block;margin-top:.6rem">All orders <i class="fas fa-arrow-right"></i></a>
                    <?php endif; ?>
                </section>

                <div>
                    <section class="st-card" aria-labelledby="cartTitle">
                        <h2 id="cartTitle"><i class="fas fa-cart-shopping"></i> In your cart</h2>
                        <?php if (!$cart_lines): ?>
                            <p class="bd-empty">Your cart is empty.</p>
                            <a href="product-list.php" class="st-btn st-btn-outline st-btn-sm">Browse products</a>
                        <?php else: ?>
                            <?php foreach ($cart_lines as $it): $img = store_image($it['image'], true); ?>
                                <div class="bd-cart-line">
                                    <span class="co-thumb"><?php if ($img): ?><img src="<?php echo store_e($img); ?>" alt="" loading="lazy" width="480" height="360"><?php else: ?><i class="fas fa-box-open"></i><?php endif; ?></span>
                                    <div style="min-width:0">
                                        <div style="font-weight:600;font-size:.9rem;white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><?php echo store_e($it['name']); ?></div>
                                        <small style="color:#64748b"><?php echo (int) $it['quantity']; ?> &times; <?php echo store_money($it['price']); ?><?php echo $it['problem'] ? ' &middot; needs attention' : ''; ?></small>
                                    </div>
                                    <strong style="white-space:nowrap"><?php echo store_money($it['line_total']); ?></strong>
                                </div>
                            <?php endforeach; ?>
                            <div class="ct-row total"><span>Total</span><span><?php echo store_money($cart_total ?? 0); ?></span></div>
                            <a href="<?php echo !empty($cart_problem) ? 'cart.php' : 'checkout.php'; ?>" class="st-btn st-btn-primary st-btn-block" style="margin-top:.75rem">
                                <?php echo !empty($cart_problem) ? '<i class="fas fa-cart-shopping"></i> Review cart' : '<i class="fas fa-lock"></i> Checkout'; ?>
                            </a>
                        <?php endif; ?>
                    </section>

                    <?php if ($to_review): ?>
                        <section class="st-card" aria-labelledby="reviewTitle">
                            <h2 id="reviewTitle"><i class="fas fa-star" style="color:#f59e0b"></i> Review your purchases</h2>
                            <?php foreach ($to_review as $p): $img = store_image($p['image'], true); ?>
                                <div class="bd-cart-line">
                                    <span class="co-thumb"><?php if ($img): ?><img src="<?php echo store_e($img); ?>" alt="" loading="lazy" width="480" height="360"><?php else: ?><i class="fas fa-box-open"></i><?php endif; ?></span>
                                    <div style="font-weight:600;font-size:.9rem;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?php echo store_e($p['name']); ?></div>
                                    <a href="product.php?id=<?php echo (int) $p['id']; ?>#review-form" class="st-btn st-btn-outline st-btn-sm">Review</a>
                                </div>
                            <?php endforeach; ?>
                        </section>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($recommended): ?>
                <section class="st-section" aria-labelledby="recoTitle">
                    <div class="st-section-head">
                        <div>
                            <h2 id="recoTitle">Recommended for you</h2>
                            <p>Based on what you ordered and saved</p>
                        </div>
                        <a class="st-more" href="product-list.php">See all <i class="fas fa-arrow-right"></i></a>
                    </div>
                    <div class="st-grid">
                        <?php foreach ($recommended as $p) { store_product_card($p, $role, $user_id, 'buyer-dashboard.php'); } ?>
                    </div>
                </section>
            <?php endif; ?>
        </div>
    </main>

    <?php include 'includes/footer.php'; ?>
</body>
</html>
