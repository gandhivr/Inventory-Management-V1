<?php
/**
 * Seller orders
 * - Tabs: all / to handle / shipped / delivered / cancelled, with counts; search by order number or buyer
 * - Each order shows only this seller's items and their value ("your items"), where to ship,
 *   the next step buttons (Confirm, Mark shipped, Mark delivered, Cancel) and the packing slip
 * - Cancelled orders are not counted as sales
 */
require_once 'config/database.php';
require_once 'includes/address-helpers.php';
require_once 'includes/seller.php';

$user_id = seller_require_login();
$role = 'supplier';
ensureOrderShippingColumns($pdo);

$per_page = 10;
$tabs = [
    'all'       => ['label' => 'All orders', 'sql' => '1 = 1'],
    'todo'      => ['label' => 'To handle',  'sql' => "COALESCE(o.status, '') IN ('', 'pending', 'processing')"],
    'shipped'   => ['label' => 'Shipped',    'sql' => "o.status = 'shipped'"],
    'delivered' => ['label' => 'Delivered',  'sql' => "o.status = 'completed'"],
    'cancelled' => ['label' => 'Cancelled',  'sql' => "o.status = 'cancelled'"],
];
$tab = isset($_GET['tab']) && is_string($_GET['tab']) && isset($tabs[$_GET['tab']]) ? $_GET['tab'] : 'all';
$page = isset($_GET['page']) && is_scalar($_GET['page']) ? max(1, (int) $_GET['page']) : 1;
$q = isset($_GET['q']) && is_string($_GET['q']) ? mb_substr(trim($_GET['q']), 0, 60) : '';

// Orders that contain at least one of this seller's products
$mine_sql = 'o.id IN (SELECT oi2.order_id FROM order_items oi2 JOIN products p2 ON p2.id = oi2.product_id WHERE p2.supplier_id = ?)';

$counts = array_fill_keys(array_keys($tabs), 0);
$orders = [];
$items_by_order = [];
$totals = ['amount' => 0.0, 'units' => 0];
$load_error = false;
$pages = 1;

try {
    $stmt = $pdo->prepare("SELECT COALESCE(o.status, '') AS status, COUNT(*) AS n FROM orders o WHERE $mine_sql GROUP BY COALESCE(o.status, '')");
    $stmt->execute([$user_id]);
    foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $status => $n) {
        $n = (int) $n;
        $counts['all'] += $n;
        if ($status === 'shipped') {
            $counts['shipped'] += $n;
        } elseif ($status === 'completed') {
            $counts['delivered'] += $n;
        } elseif ($status === 'cancelled') {
            $counts['cancelled'] += $n;
        } else {
            $counts['todo'] += $n;
        }
    }

    $stmt = $pdo->prepare('SELECT COALESCE(SUM(oi.price * oi.quantity), 0) AS amount, COALESCE(SUM(oi.quantity), 0) AS units
                           FROM orders o JOIN order_items oi ON oi.order_id = o.id JOIN products p ON p.id = oi.product_id
                           WHERE p.supplier_id = ? AND ' . seller_sale_sql());
    $stmt->execute([$user_id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $totals = ['amount' => (float) $row['amount'], 'units' => (int) $row['units']];

    // Filters for the list
    $where = [$mine_sql, $tabs[$tab]['sql']];
    $args = [$user_id];
    if ($q !== '') {
        if (preg_match('/^#?\s*(\d+)$/', $q, $m)) {
            $where[] = 'o.id = ?';
            $args[] = (int) $m[1];
        } else {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
            $where[] = '(o.shipping_name LIKE ? OR u.name LIKE ? OR u.username LIKE ?)';
            array_push($args, $like, $like, $like);
        }
    }
    $where_sql = implode(' AND ', $where);

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM orders o JOIN users u ON u.id = o.user_id WHERE $where_sql");
    $stmt->execute($args);
    $total_in_view = (int) $stmt->fetchColumn();
    $pages = max(1, (int) ceil($total_in_view / $per_page));
    $page = min($page, $pages);
    $offset = ($page - 1) * $per_page;

    $stmt = $pdo->prepare("SELECT o.id, o.status, o.created_at, o.total_amount, o.delivery_notes,
                                  COALESCE(NULLIF(o.shipping_name, ''), NULLIF(u.name, ''), u.username) AS ship_name,
                                  COALESCE(NULLIF(o.shipping_phone, ''), (SELECT bp.phone FROM buyer_profile bp WHERE bp.user_id = u.id LIMIT 1), '') AS ship_phone,
                                  COALESCE(NULLIF(o.shipping_address, ''), (SELECT bp.address FROM buyer_profile bp WHERE bp.user_id = u.id LIMIT 1), '') AS ship_address
                           FROM orders o JOIN users u ON u.id = o.user_id
                           WHERE $where_sql
                           ORDER BY o.created_at DESC, o.id DESC
                           LIMIT $per_page OFFSET $offset");
    $stmt->execute($args);
    $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if ($orders) {
        $ids = implode(',', array_map('intval', array_column($orders, 'id')));
        $stmt = $pdo->prepare("SELECT oi.order_id, oi.product_id, oi.quantity, oi.price, p.name, p.image, p.supplier_id, COALESCE(p.is_deleted, 0) AS is_deleted
                               FROM order_items oi JOIN products p ON p.id = oi.product_id
                               WHERE oi.order_id IN ($ids) ORDER BY oi.id");
        $stmt->execute();
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $it) {
            $oid = (int) $it['order_id'];
            if ((int) $it['supplier_id'] === $user_id) {
                $items_by_order[$oid]['mine'][] = $it;
            } else {
                $items_by_order[$oid]['other'] = ($items_by_order[$oid]['other'] ?? 0) + 1;
            }
        }
    }
} catch (PDOException $e) {
    error_log('supplier-orders: ' . $e->getMessage());
    $load_error = true;
}

/** This page's URL with its tab / search / page, for the buttons to come back to. */
function so_url($tab, $q, $page)
{
    $params = array_filter(['tab' => $tab === 'all' ? null : $tab, 'q' => $q === '' ? null : $q, 'page' => $page > 1 ? $page : null]);
    return 'supplier-orders.php' . ($params ? '?' . http_build_query($params) : '');
}
$self_url = so_url($tab, $q, $page);
$footer_categories = store_categories($pdo);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Orders - Seller Hub - ProStock</title>
    <?php store_head_assets(); ?>
    <?php seller_head_assets(); ?>
</head>
<body class="st-page">
    <a class="st-skip" href="#main">Skip to content</a>
    <?php include 'includes/navbar.php'; ?>

    <main id="main" class="st-main">
        <div class="st-container">
            <div class="st-page-head">
                <div>
                    <h1>Orders</h1>
                    <p><?php echo store_money($totals['amount']); ?> in sales &middot; <?php echo $totals['units']; ?> <?php echo $totals['units'] === 1 ? 'item' : 'items'; ?> sold (cancelled orders not counted)</p>
                </div>
                <div class="sh-actions">
                    <a href="supplier-export-orders-csv.php" class="st-btn st-btn-outline"><i class="fas fa-file-csv"></i> Export CSV</a>
                    <a href="supplier-export-orders-pdf.php" target="_blank" rel="noopener" class="st-btn st-btn-outline"><i class="fas fa-file-pdf"></i> Export PDF</a>
                </div>
            </div>

            <?php store_flash(); ?>
            <?php if ($load_error): ?>
                <div class="st-alert st-alert-error" role="alert"><i class="fas fa-circle-exclamation"></i><span>We couldn't load your orders. Please refresh the page.</span></div>
            <?php endif; ?>

            <div class="so-toolbar">
                <nav class="od-tabs" aria-label="Filter orders">
                    <?php foreach ($tabs as $key => $t): ?>
                        <a href="<?php echo store_e(so_url($key, $q, 1)); ?>" class="<?php echo $tab === $key ? 'active' : ''; ?>"<?php echo $tab === $key ? ' aria-current="page"' : ''; ?>>
                            <?php echo $t['label']; ?> <span class="n"><?php echo $counts[$key]; ?></span>
                        </a>
                    <?php endforeach; ?>
                </nav>
                <form method="GET" action="supplier-orders.php" class="so-search" role="search">
                    <?php if ($tab !== 'all'): ?><input type="hidden" name="tab" value="<?php echo store_e($tab); ?>"><?php endif; ?>
                    <label class="st-sr" for="soQ">Search orders</label>
                    <input type="search" id="soQ" name="q" class="st-input" placeholder="Order number or buyer name" value="<?php echo store_e($q); ?>">
                    <button type="submit" class="st-btn st-btn-outline"><i class="fas fa-magnifying-glass"></i><span class="st-sr">Search</span></button>
                </form>
            </div>

            <?php if (!$orders && !$load_error): ?>
                <div class="st-empty">
                    <i class="fas fa-inbox"></i>
                    <?php if ($counts['all'] === 0): ?>
                        <h2>No orders yet</h2>
                        <p>When a buyer orders one of your products, it shows up here.</p>
                        <div class="st-empty-actions"><a href="supplier-products.php" class="st-btn st-btn-primary"><i class="fas fa-boxes-stacked"></i> Check your stock</a></div>
                    <?php else: ?>
                        <h2>Nothing here</h2>
                        <p><?php echo $q !== '' ? 'No orders match "' . store_e($q) . '".' : 'You have no ' . strtolower($tabs[$tab]['label']) . ' orders.'; ?></p>
                        <div class="st-empty-actions"><a href="supplier-orders.php" class="st-btn st-btn-outline">See all orders</a></div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php foreach ($orders as $o):
                $oid = (int) $o['id'];
                $status = seller_status($o['status']);
                $mine = $items_by_order[$oid]['mine'] ?? [];
                $other = (int) ($items_by_order[$oid]['other'] ?? 0);
                $my_amount = 0.0;
                $my_units = 0;
                foreach ($mine as $it) {
                    $my_amount += (float) $it['price'] * (int) $it['quantity'];
                    $my_units += (int) $it['quantity'];
                }
                $buttons = seller_action_buttons($oid, $o['status'], $other > 0, $self_url);
            ?>
                <article class="od-card" aria-labelledby="order-<?php echo $oid; ?>">
                    <header class="od-head">
                        <div><span>Order</span><strong id="order-<?php echo $oid; ?>">#<?php echo $oid; ?></strong></div>
                        <div><span>Placed</span><strong><?php echo date('j M Y, g:i A', strtotime($o['created_at'])); ?></strong></div>
                        <div><span>Your items</span><strong><?php echo store_money($my_amount); ?><?php if ($other > 0): ?><small class="so-share">of a <?php echo store_money($o['total_amount']); ?> order</small><?php endif; ?></strong></div>
                        <div><span>Units</span><strong><?php echo $my_units; ?></strong></div>
                        <?php echo order_status_badge($status); ?>
                    </header>
                    <div class="od-body">
                        <div class="od-items">
                            <?php foreach ($mine as $it):
                                $img = store_image($it['image'], true);
                                $gone = (int) $it['is_deleted'] === 1; ?>
                                <div class="od-item">
                                    <span class="od-thumb"><?php if ($img): ?><img src="<?php echo store_e($img); ?>" alt="" loading="lazy" width="480" height="360"><?php else: ?><i class="fas fa-box-open"></i><?php endif; ?></span>
                                    <div>
                                        <?php if ($gone): ?>
                                            <span class="nm"><?php echo store_e($it['name']); ?></span> <small>(removed from your shop)</small>
                                        <?php else: ?>
                                            <a href="product.php?id=<?php echo (int) $it['product_id']; ?>"><?php echo store_e($it['name']); ?></a>
                                        <?php endif; ?>
                                        <small><?php echo (int) $it['quantity']; ?> &times; <?php echo store_money($it['price']); ?> = <?php echo store_money((float) $it['price'] * (int) $it['quantity']); ?></small>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                            <?php if ($other > 0): ?>
                                <p class="so-note"><i class="fas fa-circle-info"></i> This order also has <?php echo $other; ?> <?php echo $other === 1 ? 'item' : 'items'; ?> from other sellers. Only your items are shown<?php echo in_array($status, ['pending', 'processing'], true) ? ', and only the admin can cancel it' : ''; ?>.</p>
                            <?php endif; ?>
                        </div>
                        <div class="od-side">
                            <div class="so-ship">
                                <strong><i class="fas fa-location-dot"></i> Ship to <?php echo store_e($o['ship_name']); ?></strong>
                                <?php if (trim((string) $o['ship_address']) !== ''): ?>
                                    <?php echo store_e(preg_replace('/\s+/', ' ', trim((string) $o['ship_address']))); ?><br>
                                <?php else: ?>
                                    <span class="warn">No delivery address given</span><br>
                                <?php endif; ?>
                                <?php if (trim((string) $o['ship_phone']) !== ''): ?><i class="fas fa-phone"></i> <?php echo store_e($o['ship_phone']); ?><?php endif; ?>
                                <?php if (trim((string) $o['delivery_notes']) !== ''): ?><br><i class="fas fa-note-sticky"></i> <?php echo store_e($o['delivery_notes']); ?><?php endif; ?>
                            </div>
                            <div class="od-actions">
                                <?php echo $buttons; ?>
                                <a href="packing-slip.php?order_id=<?php echo $oid; ?>" class="st-btn st-btn-sm st-btn-outline" target="_blank" rel="noopener"><i class="fas fa-print"></i> Packing slip</a>
                                <a href="order-details.php?id=<?php echo $oid; ?>" class="st-btn st-btn-sm st-btn-ghost"><i class="fas fa-eye"></i> Details</a>
                            </div>
                        </div>
                    </div>
                </article>
            <?php endforeach; ?>

            <?php if ($pages > 1): ?>
                <nav class="st-pager" aria-label="Pages">
                    <?php for ($i = 1; $i <= $pages; $i++): ?>
                        <?php if ($i === $page): ?>
                            <span class="current" aria-current="page"><?php echo $i; ?></span>
                        <?php else: ?>
                            <a href="<?php echo store_e(so_url($tab, $q, $i)); ?>"><?php echo $i; ?></a>
                        <?php endif; ?>
                    <?php endfor; ?>
                </nav>
            <?php endif; ?>
        </div>
    </main>

    <?php include 'includes/footer.php'; ?>
</body>
</html>
