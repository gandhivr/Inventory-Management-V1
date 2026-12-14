<?php
/**
 * "Order placed" page, shown right after checkout (buyers only, their own orders only).
 * Shows the order number, the tracking timeline (starts at "Order placed"),
 * the delivery address, the items and what happens next.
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
$order_id = isset($_GET['order_id']) && is_scalar($_GET['order_id']) ? (int) $_GET['order_id'] : 0;
if ($order_id <= 0) {
    header('Location: buyer-orders.php');
    exit();
}
ensureOrderShippingColumns($pdo);

try {
    $stmt = $pdo->prepare("SELECT o.*, u.name AS buyer_full_name, bp.address AS profile_address, bp.phone AS profile_phone
                           FROM orders o
                           JOIN users u ON u.id = o.user_id
                           LEFT JOIN buyer_profile bp ON bp.user_id = o.user_id
                           WHERE o.id = ? AND o.user_id = ?");
    $stmt->execute([$order_id, $user_id]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$order) {
        header('Location: buyer-orders.php?' . http_build_query(['error' => 'Order not found.']));
        exit();
    }

    $stmt = $pdo->prepare("SELECT oi.product_id, oi.quantity, oi.price, p.name, p.image,
                                  COALESCE(NULLIF(sp.company_name, ''), u.username) AS store_name
                           FROM order_items oi
                           JOIN products p ON p.id = oi.product_id
                           JOIN users u ON u.id = p.supplier_id
                           LEFT JOIN supplier_profile sp ON sp.user_id = u.id
                           WHERE oi.order_id = ?
                           ORDER BY oi.id");
    $stmt->execute([$order_id]);
    $order_items = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $timeline = order_timeline($pdo, $order);
} catch (PDOException $e) {
    header('Location: buyer-orders.php?' . http_build_query(['error' => 'We could not load that order.']));
    exit();
}

$ship_name = trim((string) ($order['shipping_name'] ?? '')) ?: trim((string) ($order['buyer_full_name'] ?? ''));
$ship_phone = trim((string) ($order['shipping_phone'] ?? '')) ?: trim((string) ($order['profile_phone'] ?? ''));
$ship_addr = trim((string) ($order['shipping_address'] ?? '')) ?: trim((string) ($order['profile_address'] ?? ''));
$ship_notes = trim((string) ($order['delivery_notes'] ?? ''));
$units = array_sum(array_map('intval', array_column($order_items, 'quantity')));
$footer_categories = store_categories($pdo);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Order #<?php echo $order_id; ?> placed - ProStock</title>
    <?php store_head_assets(); ?>
</head>
<body class="st-page">
    <a class="st-skip" href="#main">Skip to content</a>
    <?php include 'includes/navbar.php'; ?>

    <main id="main" class="st-main">
        <div class="st-container">
            <ol class="co-steps" aria-label="Checkout steps">
                <li class="done"><span class="num"><i class="fas fa-check"></i></span> Cart</li>
                <li class="done"><span class="num"><i class="fas fa-check"></i></span> Delivery</li>
                <li class="now" aria-current="step"><span class="num">3</span> Done</li>
            </ol>

            <section class="os-hero" aria-labelledby="okTitle">
                <span class="os-check"><i class="fas fa-check" aria-hidden="true"></i></span>
                <h1 id="okTitle">Thank you! Your order is placed.</h1>
                <p>We've sent it to the seller<?php echo count(array_unique(array_column($order_items, 'store_name'))) > 1 ? 's' : ''; ?>. You'll see each step below and in My Orders as it moves along.</p>
                <div class="os-meta">
                    <span>Order <strong>#<?php echo $order_id; ?></strong></span>
                    <span>Placed <strong><?php echo date('j M Y, g:i A', strtotime($order['created_at'])); ?></strong></span>
                    <span>Total <strong><?php echo store_money($order['total_amount']); ?></strong></span>
                    <span>Status <?php echo order_status_badge($order['status']); ?></span>
                </div>
                <div class="os-track"><?php echo order_render_timeline($timeline); ?></div>
                <div class="os-actions">
                    <a href="order-details.php?id=<?php echo $order_id; ?>" class="st-btn st-btn-primary"><i class="fas fa-location-dot"></i> Track this order</a>
                    <a href="product-list.php" class="st-btn st-btn-outline"><i class="fas fa-store"></i> Continue shopping</a>
                </div>
            </section>

            <div class="os-grid">
                <section class="st-card" aria-labelledby="itemsTitle">
                    <h2 id="itemsTitle"><i class="fas fa-box-open"></i> Items (<?php echo $units; ?>)</h2>
                    <?php foreach ($order_items as $it): $img = store_image($it['image'], true); ?>
                        <div class="co-line">
                            <span class="co-thumb"><?php if ($img): ?><img src="<?php echo store_e($img); ?>" alt="" loading="lazy" width="480" height="360"><?php else: ?><i class="fas fa-box-open"></i><?php endif; ?></span>
                            <div>
                                <a class="nm" href="product.php?id=<?php echo (int) $it['product_id']; ?>" style="color:inherit;text-decoration:none"><?php echo store_e($it['name']); ?></a>
                                <small><?php echo (int) $it['quantity']; ?> &times; <?php echo store_money($it['price']); ?> &middot; <?php echo store_e($it['store_name']); ?></small>
                            </div>
                            <span class="amt"><?php echo store_money((float) $it['price'] * (int) $it['quantity']); ?></span>
                        </div>
                    <?php endforeach; ?>
                    <div class="ct-row total"><span>Total (pay on delivery)</span><span><?php echo store_money($order['total_amount']); ?></span></div>
                </section>

                <div>
                    <section class="st-card" aria-labelledby="addrTitle">
                        <h2 id="addrTitle"><i class="fas fa-location-dot"></i> Delivering to</h2>
                        <?php if ($ship_addr !== ''): ?>
                            <div class="st-address">
                                <strong><?php echo store_e($ship_name); ?></strong><?php if ($ship_phone !== ''): ?> &middot; <?php echo store_e($ship_phone); ?><?php endif; ?><br>
                                <?php echo nl2br(store_e($ship_addr)); ?>
                                <?php if ($ship_notes !== ''): ?><br><em><?php echo store_e($ship_notes); ?></em><?php endif; ?>
                            </div>
                        <?php else: ?>
                            <p class="st-address">No delivery address on this order. <a href="buyer-profile.php">Add your address</a>.</p>
                        <?php endif; ?>
                    </section>
                    <section class="st-card" aria-labelledby="nextTitle">
                        <h2 id="nextTitle"><i class="fas fa-list-check"></i> What happens next</h2>
                        <ul class="ct-assure" style="margin-top:0">
                            <li><i class="fas fa-store"></i>The seller confirms and packs your order</li>
                            <li><i class="fas fa-truck-fast"></i>You'll see "Shipped" when it's on the way</li>
                            <li><i class="fas fa-ban"></i>Changed your mind? Cancel for free while it's still pending</li>
                        </ul>
                    </section>
                </div>
            </div>
        </div>
    </main>

    <?php include 'includes/footer.php'; ?>
</body>
</html>
