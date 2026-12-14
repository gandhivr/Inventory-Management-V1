<?php
/**
 * My Orders (buyers)
 * - Tabs: All / Active / Delivered / Cancelled, 10 orders per page.
 * - Each order: items with photos, a small progress tracker, the delivery address,
 *   "Track order", "Cancel order" (only while pending) and review links for delivered items.
 * - Every name is HTML-escaped (the old table printed product names as raw HTML).
 */
session_start();
require_once 'config/database.php';
require_once 'includes/address-helpers.php';
require_once 'includes/store.php';
require_once 'includes/orders.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'buyer') {
    header('Location: login.php?' . http_build_query(['redirect' => 'index.php', 'notice' => 'Sign in to see your orders.']));
    exit();
}
ensureOrderShippingColumns($pdo);

$user_id = (int) $_SESSION['user_id'];
$role = 'buyer';
$per_page = 10;

$tabs = [
    'all'       => ['label' => 'All orders', 'sql' => '1 = 1'],
    'active'    => ['label' => 'Active',     'sql' => "(o.status IN ('pending', 'processing', 'shipped') OR o.status IS NULL OR o.status = '')"],
    'delivered' => ['label' => 'Delivered',  'sql' => "o.status = 'completed'"],
    'cancelled' => ['label' => 'Cancelled',  'sql' => "o.status = 'cancelled'"],
];
$tab = isset($_GET['tab']) && is_string($_GET['tab']) && isset($tabs[$_GET['tab']]) ? $_GET['tab'] : 'all';
$page = isset($_GET['page']) && is_scalar($_GET['page']) ? max(1, (int) $_GET['page']) : 1;

$orders = [];
$items_by_order = [];
$timelines = [];
$reviewed = [];
$counts = ['all' => 0, 'active' => 0, 'delivered' => 0, 'cancelled' => 0];
$total_in_tab = 0;
$load_error = false;

try {
    $stmt = $pdo->prepare('SELECT status, COUNT(*) FROM orders WHERE user_id = ? GROUP BY status');
    $stmt->execute([$user_id]);
    foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $status => $n) {
        $n = (int) $n;
        $counts['all'] += $n;
        if ($status === 'completed') {
            $counts['delivered'] += $n;
        } elseif ($status === 'cancelled') {
            $counts['cancelled'] += $n;
        } else {
            $counts['active'] += $n;
        }
    }
    $total_in_tab = $counts[$tab];
    $pages = max(1, (int) ceil($total_in_tab / $per_page));
    $page = min($page, $pages);
    $offset = ($page - 1) * $per_page;

    $stmt = $pdo->prepare("SELECT o.id, o.total_amount, o.status, o.created_at, o.shipping_name, o.shipping_address
                           FROM orders o
                           WHERE o.user_id = ? AND {$tabs[$tab]['sql']}
                           ORDER BY o.created_at DESC, o.id DESC
                           LIMIT $per_page OFFSET $offset");
    $stmt->execute([$user_id]);
    $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if ($orders) {
        $ids = array_map('intval', array_column($orders, 'id'));
        $stmt = $pdo->query('SELECT oi.order_id, oi.product_id, oi.quantity, oi.price, p.name, p.image, COALESCE(p.is_deleted, 0) AS is_deleted
                             FROM order_items oi JOIN products p ON p.id = oi.product_id
                             WHERE oi.order_id IN (' . implode(',', $ids) . ') ORDER BY oi.id');
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $items_by_order[(int) $row['order_id']][] = $row;
        }
        foreach ($orders as $o) {
            $timelines[(int) $o['id']] = order_timeline($pdo, $o);
        }
        try {
            $stmt = $pdo->prepare('SELECT product_id FROM product_reviews WHERE user_id = ?');
            $stmt->execute([$user_id]);
            $reviewed = array_flip(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
        } catch (PDOException $e) {
            $reviewed = [];
        }
    }
} catch (PDOException $e) {
    error_log('buyer-orders: ' . $e->getMessage());
    $load_error = true;
    $pages = 1;
}

$footer_categories = store_categories($pdo);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My orders - ProStock</title>
    <?php store_head_assets(); ?>
</head>
<body class="st-page">
    <a class="st-skip" href="#main">Skip to content</a>
    <?php include 'includes/navbar.php'; ?>

    <main id="main" class="st-main">
        <div class="st-container">
            <div class="st-page-head">
                <div>
                    <h1>My orders</h1>
                    <p>Track deliveries, cancel pending orders and review what you bought.</p>
                </div>
                <a href="product-list.php" class="st-btn st-btn-outline"><i class="fas fa-store"></i> Continue shopping</a>
            </div>

            <?php store_flash(); ?>
            <?php if ($load_error): ?>
                <div class="st-alert st-alert-error" role="alert"><i class="fas fa-circle-exclamation"></i><span>We couldn't load your orders. Please refresh the page.</span></div>
            <?php endif; ?>

            <nav class="od-tabs" aria-label="Filter orders">
                <?php foreach ($tabs as $key => $t): ?>
                    <a href="buyer-orders.php<?php echo $key === 'all' ? '' : '?tab=' . $key; ?>" class="<?php echo $tab === $key ? 'active' : ''; ?>"<?php echo $tab === $key ? ' aria-current="page"' : ''; ?>>
                        <?php echo $t['label']; ?> <span class="n"><?php echo $counts[$key]; ?></span>
                    </a>
                <?php endforeach; ?>
            </nav>

            <?php if (!$orders && !$load_error): ?>
                <div class="st-empty">
                    <i class="fas fa-receipt"></i>
                    <?php if ($counts['all'] === 0): ?>
                        <h2>No orders yet</h2>
                        <p>When you place an order, you can follow it here step by step.</p>
                    <?php else: ?>
                        <h2>Nothing here</h2>
                        <p>You have no <?php echo strtolower($tabs[$tab]['label']); ?> orders.</p>
                    <?php endif; ?>
                    <div class="st-empty-actions">
                        <a href="product-list.php" class="st-btn st-btn-primary"><i class="fas fa-store"></i> Start shopping</a>
                        <?php if ($tab !== 'all'): ?><a href="buyer-orders.php" class="st-btn st-btn-outline">See all orders</a><?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>

            <?php foreach ($orders as $o):
                $oid = (int) $o['id'];
                $status = $o['status'] ?: 'pending';
                $o_items = $items_by_order[$oid] ?? [];
                $units = array_sum(array_map('intval', array_column($o_items, 'quantity')));
            ?>
                <article class="od-card" aria-labelledby="order-<?php echo $oid; ?>">
                    <header class="od-head">
                        <div><span>Order</span><strong id="order-<?php echo $oid; ?>">#<?php echo $oid; ?></strong></div>
                        <div><span>Placed</span><strong><?php echo date('j M Y', strtotime($o['created_at'])); ?></strong></div>
                        <div><span>Total</span><strong><?php echo store_money($o['total_amount']); ?></strong></div>
                        <div><span>Items</span><strong><?php echo $units; ?></strong></div>
                        <?php echo order_status_badge($status); ?>
                    </header>
                    <div class="od-body">
                        <div class="od-items">
                            <?php foreach ($o_items as $it):
                                $pid = (int) $it['product_id'];
                                $img = store_image($it['image'], true);
                                $gone = (int) $it['is_deleted'] === 1;
                            ?>
                                <div class="od-item">
                                    <span class="od-thumb"><?php if ($img): ?><img src="<?php echo store_e($img); ?>" alt="" loading="lazy" width="480" height="360"><?php else: ?><i class="fas fa-box-open"></i><?php endif; ?></span>
                                    <div>
                                        <?php if ($gone): ?>
                                            <span class="nm"><?php echo store_e($it['name']); ?></span>
                                        <?php else: ?>
                                            <a href="product.php?id=<?php echo $pid; ?>"><?php echo store_e($it['name']); ?></a>
                                        <?php endif; ?>
                                        <small><?php echo (int) $it['quantity']; ?> &times; <?php echo store_money($it['price']); ?></small>
                                        <?php if ($status === 'completed' && !$gone): ?>
                                            <a class="od-review" href="product.php?id=<?php echo $pid; ?>#review-form">
                                                <i class="fas fa-star"></i> <?php echo isset($reviewed[$pid]) ? 'Edit your review' : 'Write a review'; ?>
                                            </a>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="od-side">
                            <?php echo order_render_timeline($timelines[$oid], true); ?>
                            <?php if (trim((string) $o['shipping_address']) !== ''): ?>
                                <div class="od-addr"><i class="fas fa-location-dot"></i><?php echo store_e(trim((string) $o['shipping_name'])); ?>, <?php echo store_e(preg_replace('/\s+/', ' ', trim((string) $o['shipping_address']))); ?></div>
                            <?php endif; ?>
                            <div class="od-actions">
                                <a href="order-details.php?id=<?php echo $oid; ?>" class="st-btn st-btn-primary st-btn-sm"><i class="fas fa-location-dot"></i> Track order</a>
                                <?php if (order_buyer_can_cancel($status)): ?>
                                    <form action="cancel-order.php" method="POST" data-confirm="Cancel order #<?php echo $oid; ?>? The items go back into stock." data-once>
                                        <?php echo csrf_field(); ?>
                                        <input type="hidden" name="order_id" value="<?php echo $oid; ?>">
                                        <input type="hidden" name="return" value="buyer-orders">
                                        <button type="submit" class="st-btn st-btn-danger st-btn-sm"><i class="fas fa-ban"></i> Cancel order</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </article>
            <?php endforeach; ?>

            <?php if (($pages ?? 1) > 1): ?>
                <nav class="st-pager" aria-label="Pages">
                    <?php for ($i = 1; $i <= $pages; $i++):
                        $q = array_filter(['tab' => $tab === 'all' ? null : $tab, 'page' => $i > 1 ? $i : null]); ?>
                        <?php if ($i === $page): ?>
                            <span class="current" aria-current="page"><?php echo $i; ?></span>
                        <?php else: ?>
                            <a href="buyer-orders.php<?php echo $q ? '?' . http_build_query($q) : ''; ?>"><?php echo $i; ?></a>
                        <?php endif; ?>
                    <?php endfor; ?>
                </nav>
            <?php endif; ?>
        </div>
    </main>

    <?php include 'includes/footer.php'; ?>
</body>
</html>
