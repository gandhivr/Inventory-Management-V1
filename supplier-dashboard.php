<?php
/**
 * Seller Hub (supplier dashboard)
 * - Tiles: orders to handle, products for sale, low stock, rating
 * - Sales of the last 30 days: total, change against the 30 days before, and a daily bar chart
 *   (cancelled orders don't count; only this seller's own items count)
 * - Orders waiting for the seller, with "Confirm" / "Mark shipped" buttons and the packing slip
 * - Low stock with "runs out in about N days" and a quick restock box
 * - Best sellers of the last 30 days and the latest reviews
 */
require_once 'config/database.php';
require_once 'includes/seller.php';

$user_id = seller_require_login();
$role = 'supplier';

$profile = seller_profile($pdo, $user_id);
$kpi = ['to_handle' => 0, 'pending' => 0, 'shipped' => 0, 'live' => 0, 'low' => 0, 'out' => 0, 'rating' => null, 'reviews' => 0];
$daily = [];
$sales = ['amount' => 0.0, 'orders' => 0, 'units' => 0, 'prev' => 0.0];
$to_handle = [];
$low_stock = [];
$best = [];
$reviews = [];
$load_error = false;

try {
    // Orders waiting for this seller (pending or processing; an empty status counts as pending)
    $stmt = $pdo->prepare("SELECT COUNT(DISTINCT CASE WHEN COALESCE(o.status, '') IN ('', 'pending', 'processing') THEN o.id END) AS to_handle,
                                  COUNT(DISTINCT CASE WHEN COALESCE(o.status, '') IN ('', 'pending') THEN o.id END) AS pending,
                                  COUNT(DISTINCT CASE WHEN o.status = 'shipped' THEN o.id END) AS shipped
                           FROM orders o JOIN order_items oi ON oi.order_id = o.id JOIN products p ON p.id = oi.product_id
                           WHERE p.supplier_id = ?");
    $stmt->execute([$user_id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $kpi['to_handle'] = (int) $row['to_handle'];
    $kpi['pending'] = (int) $row['pending'];
    $kpi['shipped'] = (int) $row['shipped'];

    $stmt = $pdo->prepare('SELECT COALESCE(SUM(is_hidden = 0), 0) AS live,
                                  COALESCE(SUM(is_hidden = 1), 0) AS hidden,
                                  COALESCE(SUM(stock_quantity < ' . SELLER_LOW_STOCK . '), 0) AS low,
                                  COALESCE(SUM(stock_quantity <= 0), 0) AS out_of_stock
                           FROM products WHERE supplier_id = ? AND COALESCE(is_deleted, 0) = 0');
    $stmt->execute([$user_id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $kpi['live'] = (int) $row['live'];
    $kpi['hidden'] = (int) $row['hidden'];
    $kpi['low'] = (int) $row['low'];
    $kpi['out'] = (int) $row['out_of_stock'];

    try {
        $stmt = $pdo->prepare('SELECT ROUND(AVG(r.rating), 1) AS rating, COUNT(*) AS n
                               FROM product_reviews r JOIN products p ON p.id = r.product_id WHERE p.supplier_id = ?');
        $stmt->execute([$user_id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $kpi['reviews'] = (int) $row['n'];
        $kpi['rating'] = $kpi['reviews'] > 0 ? (float) $row['rating'] : null;
    } catch (PDOException $e) {
        $kpi['reviews'] = 0; // reviews table missing (Phase 2 migration not run)
    }

    // Sales: last 30 days by day, and the 30 days before for the comparison
    $daily = seller_daily_sales($pdo, $user_id, 30);
    $stmt = $pdo->prepare("SELECT COUNT(DISTINCT o.id) AS orders, COALESCE(SUM(oi.quantity), 0) AS units
                           FROM orders o JOIN order_items oi ON oi.order_id = o.id JOIN products p ON p.id = oi.product_id
                           WHERE p.supplier_id = ? AND " . seller_sale_sql() . " AND o.created_at >= CURDATE() - INTERVAL 29 DAY");
    $stmt->execute([$user_id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $sales['orders'] = (int) $row['orders'];
    $sales['units'] = (int) $row['units'];
    $sales['amount'] = array_sum(array_column($daily, 'amount'));
    $stmt = $pdo->prepare("SELECT COALESCE(SUM(oi.price * oi.quantity), 0)
                           FROM orders o JOIN order_items oi ON oi.order_id = o.id JOIN products p ON p.id = oi.product_id
                           WHERE p.supplier_id = ? AND " . seller_sale_sql() . "
                             AND o.created_at >= CURDATE() - INTERVAL 59 DAY AND o.created_at < CURDATE() - INTERVAL 29 DAY");
    $stmt->execute([$user_id]);
    $sales['prev'] = (float) $stmt->fetchColumn();

    // Orders to handle, oldest first (first in, first out)
    $stmt = $pdo->prepare("SELECT o.id, o.status, o.created_at,
                                  COALESCE(NULLIF(o.shipping_name, ''), NULLIF(u.name, ''), u.username) AS buyer,
                                  SUM(CASE WHEN p.supplier_id = ? THEN oi.quantity ELSE 0 END) AS my_units,
                                  SUM(CASE WHEN p.supplier_id = ? THEN oi.price * oi.quantity ELSE 0 END) AS my_amount,
                                  SUM(p.supplier_id <> ?) AS other_items
                           FROM orders o
                           JOIN users u ON u.id = o.user_id
                           JOIN order_items oi ON oi.order_id = o.id
                           JOIN products p ON p.id = oi.product_id
                           WHERE COALESCE(o.status, '') IN ('', 'pending', 'processing')
                           GROUP BY o.id, o.status, o.created_at, o.shipping_name, u.name, u.username
                           HAVING my_units > 0
                           ORDER BY o.created_at ASC, o.id ASC
                           LIMIT 5");
    $stmt->execute([$user_id, $user_id, $user_id]);
    $to_handle = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Low stock (including sold out), lowest first, with a run-out estimate
    $sold = seller_units_sold($pdo, $user_id, 30);
    $stmt = $pdo->prepare('SELECT id, name, image, stock_quantity FROM products
                           WHERE supplier_id = ? AND COALESCE(is_deleted, 0) = 0 AND stock_quantity < ' . SELLER_LOW_STOCK . '
                           ORDER BY stock_quantity ASC, name ASC LIMIT 6');
    $stmt->execute([$user_id]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $p['runout'] = seller_runout($p['stock_quantity'], $sold[(int) $p['id']] ?? 0);
        $low_stock[] = $p;
    }

    // Best sellers in the last 30 days
    $stmt = $pdo->prepare("SELECT p.id, p.name, p.image, SUM(oi.quantity) AS units, SUM(oi.price * oi.quantity) AS amount
                           FROM orders o JOIN order_items oi ON oi.order_id = o.id JOIN products p ON p.id = oi.product_id
                           WHERE p.supplier_id = ? AND " . seller_sale_sql() . " AND o.created_at >= CURDATE() - INTERVAL 29 DAY
                           GROUP BY p.id, p.name, p.image
                           ORDER BY units DESC, amount DESC LIMIT 5");
    $stmt->execute([$user_id]);
    $best = $stmt->fetchAll(PDO::FETCH_ASSOC);

    try {
        $stmt = $pdo->prepare('SELECT r.rating, r.title, r.body, r.created_at, p.id AS product_id, p.name AS product_name,
                                      COALESCE(NULLIF(u.name, \'\'), u.username) AS reviewer
                               FROM product_reviews r JOIN products p ON p.id = r.product_id JOIN users u ON u.id = r.user_id
                               WHERE p.supplier_id = ? ORDER BY r.created_at DESC, r.id DESC LIMIT 3');
        $stmt->execute([$user_id]);
        $reviews = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        $reviews = [];
    }
} catch (PDOException $e) {
    error_log('supplier-dashboard: ' . $e->getMessage());
    $load_error = true;
}

// Change against the 30 days before
$delta = null;
if ($sales['prev'] > 0) {
    $delta = (int) round(($sales['amount'] - $sales['prev']) / $sales['prev'] * 100);
}

$chart_data = array_map(function ($d) {
    return ['d' => $d['date'], 'v' => $d['amount'], 'o' => $d['orders'], 'u' => $d['units']];
}, $daily);
$best_max = $best ? max(array_map('intval', array_column($best, 'units'))) : 0;
$has_address = trim($profile['address']) !== '' && trim($profile['phone']) !== '';
$footer_categories = store_categories($pdo);

/** First name / short buyer name for the lists (the full address is on the order page). */
function sh_short_name($name)
{
    $name = trim((string) $name);
    return mb_strlen($name) > 28 ? mb_substr($name, 0, 27) . '…' : $name;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Seller Hub - <?php echo store_e($profile['store_name']); ?> - ProStock</title>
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
                    <h1>Seller Hub</h1>
                    <p><i class="fas fa-store"></i> <?php echo store_e($profile['store_name']); ?> &middot; your sales, orders and stock at a glance</p>
                </div>
                <div class="sh-actions">
                    <a href="add-product.php" class="st-btn st-btn-primary"><i class="fas fa-plus"></i> Add product</a>
                    <a href="supplier-import.php" class="st-btn st-btn-outline"><i class="fas fa-file-import"></i> Import CSV</a>
                    <a href="product-list.php" class="st-btn st-btn-outline"><i class="fas fa-eye"></i> Shop view</a>
                </div>
            </div>

            <?php store_flash(); ?>
            <?php if ($load_error): ?>
                <div class="st-alert st-alert-error" role="alert"><i class="fas fa-circle-exclamation"></i><span>Some numbers could not be loaded. Please refresh the page.</span></div>
            <?php endif; ?>

            <?php if ($profile['approval_status'] === 'pending'): ?>
                <div class="st-alert st-alert-warn" role="status">
                    <i class="fas fa-hourglass-half"></i>
                    <span><strong>Your store is waiting for approval.</strong> You can add products and set up your store now. Shoppers will see your products as soon as an admin approves your store.</span>
                </div>
            <?php elseif ($profile['approval_status'] === 'rejected'): ?>
                <div class="st-alert st-alert-error" role="alert">
                    <i class="fas fa-circle-xmark"></i>
                    <span><strong>Your store was not approved, so your products are not in the shop.</strong>
                        <?php if (trim($profile['review_note']) !== ''): ?>Reason: <?php echo store_e($profile['review_note']); ?>.<?php endif; ?>
                        Fix this in your store profile and save it: your store then goes back to the admin for review.</span>
                    <a href="supplier-profile.php" class="st-alert-link">Store profile <i class="fas fa-arrow-right"></i></a>
                </div>
            <?php endif; ?>

            <?php if (!$has_address): ?>
                <div class="st-alert st-alert-warn">
                    <i class="fas fa-warehouse"></i>
                    <span><strong>Add your dispatch address.</strong> Your address and phone number appear on packing slips and tell buyers where orders ship from.</span>
                    <a href="supplier-profile.php" class="st-alert-link">Add address <i class="fas fa-arrow-right"></i></a>
                </div>
            <?php endif; ?>

            <div class="bd-stats">
                <a class="bd-stat" href="supplier-orders.php?tab=todo">
                    <i class="fas fa-clipboard-list tone-1"></i>
                    <div><strong><?php echo $kpi['to_handle']; ?></strong><span>Orders to handle</span>
                        <small><?php echo $kpi['pending']; ?> new &middot; <?php echo $kpi['shipped']; ?> on the way</small></div>
                </a>
                <a class="bd-stat" href="supplier-products.php">
                    <i class="fas fa-boxes-stacked tone-3"></i>
                    <div><strong><?php echo $kpi['live']; ?></strong><span>Products for sale</span>
                        <small><?php echo $kpi['out']; ?> sold out<?php echo !empty($kpi['hidden']) ? ' &middot; ' . (int) $kpi['hidden'] . ' hidden by admin' : ''; ?></small></div>
                </a>
                <a class="bd-stat" href="supplier-products.php?filter=low">
                    <i class="fas fa-triangle-exclamation tone-4"></i>
                    <div><strong><?php echo $kpi['low']; ?></strong><span>Low on stock</span>
                        <small>Fewer than <?php echo SELLER_LOW_STOCK; ?> left</small></div>
                </a>
                <div class="bd-stat">
                    <i class="fas fa-star tone-2"></i>
                    <div><strong><?php echo $kpi['rating'] !== null ? number_format($kpi['rating'], 1) : '–'; ?></strong><span>Average rating</span>
                        <small><?php echo $kpi['reviews']; ?> <?php echo $kpi['reviews'] === 1 ? 'review' : 'reviews'; ?></small></div>
                </div>
            </div>

            <div class="sh-grid">
                <div>
                    <section class="st-card" aria-labelledby="salesTitle">
                        <div class="sh-hero">
                            <div>
                                <h2 id="salesTitle" class="sh-hero-label">Sales in the last 30 days</h2>
                                <div class="sh-hero-value"><?php echo store_money($sales['amount']); ?></div>
                                <div class="sh-hero-sub"><?php echo $sales['orders']; ?> <?php echo $sales['orders'] === 1 ? 'order' : 'orders'; ?> &middot; <?php echo $sales['units']; ?> <?php echo $sales['units'] === 1 ? 'item' : 'items'; ?> sold &middot; cancelled orders not counted</div>
                            </div>
                            <?php if ($delta !== null): ?>
                                <span class="sh-delta <?php echo $delta > 0 ? 'up' : ($delta < 0 ? 'down' : ''); ?>">
                                    <i class="fas fa-arrow-<?php echo $delta >= 0 ? 'up' : 'down'; ?>" aria-hidden="true"></i>
                                    <?php echo abs($delta); ?>% vs the 30 days before
                                </span>
                            <?php elseif ($sales['amount'] > 0): ?>
                                <span class="sh-delta up"><i class="fas fa-seedling" aria-hidden="true"></i> No sales in the 30 days before</span>
                            <?php endif; ?>
                        </div>

                        <div class="sh-chart" id="salesChart" data-chart="<?php echo store_e(json_encode($chart_data)); ?>">
                            <?php if ($sales['amount'] <= 0): ?>
                                <div class="sh-chart-empty"><span>No sales in the last 30 days yet. New orders show up here.</span></div>
                            <?php endif; ?>
                        </div>

                        <details class="sh-tableview">
                            <summary>Show as a table</summary>
                            <div class="sh-tableview-scroll">
                                <table class="st-table">
                                    <thead><tr><th scope="col">Day</th><th scope="col" class="num">Sales</th><th scope="col" class="num">Orders</th><th scope="col" class="num">Items</th></tr></thead>
                                    <tbody>
                                        <?php foreach (array_reverse($daily) as $d): ?>
                                            <tr>
                                                <td><?php echo date('D j M', strtotime($d['date'])); ?></td>
                                                <td class="num"><?php echo store_money($d['amount']); ?></td>
                                                <td class="num"><?php echo $d['orders']; ?></td>
                                                <td class="num"><?php echo $d['units']; ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </details>
                    </section>

                    <section class="st-card" aria-labelledby="todoTitle">
                        <div class="st-card-head">
                            <h2 id="todoTitle"><i class="fas fa-clipboard-list"></i> Orders to handle</h2>
                            <a class="st-more" href="supplier-orders.php?tab=todo">All orders <i class="fas fa-arrow-right"></i></a>
                        </div>
                        <?php if (!$to_handle): ?>
                            <p class="bd-empty">You're all caught up. New orders appear here.</p>
                        <?php else: ?>
                            <?php foreach ($to_handle as $o):
                                $oid = (int) $o['id'];
                                $mixed = (int) $o['other_items'] > 0; ?>
                                <div class="sh-order">
                                    <div class="sh-order-main">
                                        <strong><a href="order-details.php?id=<?php echo $oid; ?>">Order #<?php echo $oid; ?></a></strong>
                                        <small><?php echo date('j M, g:i A', strtotime($o['created_at'])); ?> &middot; <?php echo store_e(sh_short_name($o['buyer'])); ?> &middot; <?php echo (int) $o['my_units']; ?> <?php echo (int) $o['my_units'] === 1 ? 'item' : 'items'; ?> &middot; <?php echo store_money($o['my_amount']); ?><?php echo $mixed ? ' (your items)' : ''; ?></small>
                                    </div>
                                    <?php echo order_status_badge(seller_status($o['status'])); ?>
                                    <div class="sh-order-actions">
                                        <?php echo seller_action_buttons($oid, $o['status'], $mixed, 'supplier-dashboard.php'); ?>
                                        <a href="packing-slip.php?order_id=<?php echo $oid; ?>" class="st-btn st-btn-sm st-btn-outline" target="_blank" rel="noopener"><i class="fas fa-print"></i> Packing slip</a>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </section>

                    <section class="st-card" aria-labelledby="bestTitle">
                        <div class="st-card-head">
                            <h2 id="bestTitle"><i class="fas fa-fire"></i> Best sellers (30 days)</h2>
                            <a class="st-more" href="supplier-analytics.php">Analytics <i class="fas fa-arrow-right"></i></a>
                        </div>
                        <?php if (!$best): ?>
                            <p class="bd-empty">No sales in the last 30 days yet.</p>
                        <?php else: ?>
                            <?php foreach ($best as $p): $img = store_image($p['image'], true); ?>
                                <div class="sh-row">
                                    <span class="sh-thumb"><?php if ($img): ?><img src="<?php echo store_e($img); ?>" alt="" loading="lazy" width="480" height="360"><?php else: ?><i class="fas fa-box-open"></i><?php endif; ?></span>
                                    <div class="sh-row-main">
                                        <a class="nm" href="product.php?id=<?php echo (int) $p['id']; ?>"><?php echo store_e($p['name']); ?></a>
                                        <div class="sh-meter" aria-hidden="true"><span style="width:<?php echo $best_max > 0 ? max(4, round((int) $p['units'] / $best_max * 100)) : 0; ?>%"></span></div>
                                    </div>
                                    <div class="sh-row-side" style="flex-direction:column;align-items:flex-end;gap:0">
                                        <strong><?php echo (int) $p['units']; ?> sold</strong>
                                        <span class="sh-muted"><?php echo store_money($p['amount']); ?></span>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </section>
                </div>

                <div>
                    <section class="st-card" aria-labelledby="lowTitle">
                        <div class="st-card-head">
                            <h2 id="lowTitle"><i class="fas fa-triangle-exclamation" style="color:#d97706"></i> Low stock</h2>
                            <a class="st-more" href="supplier-products.php?filter=low">Stock editor <i class="fas fa-arrow-right"></i></a>
                        </div>
                        <?php if (!$low_stock): ?>
                            <p class="bd-empty">All products have <?php echo SELLER_LOW_STOCK; ?> or more in stock.</p>
                        <?php else: ?>
                            <?php foreach ($low_stock as $p):
                                $img = store_image($p['image'], true);
                                $st = store_stock($p['stock_quantity']); ?>
                                <div class="sh-row">
                                    <span class="sh-thumb"><?php if ($img): ?><img src="<?php echo store_e($img); ?>" alt="" loading="lazy" width="480" height="360"><?php else: ?><i class="fas fa-box-open"></i><?php endif; ?></span>
                                    <div class="sh-row-main">
                                        <a class="nm" href="update-product.php?id=<?php echo (int) $p['id']; ?>"><?php echo store_e($p['name']); ?></a>
                                        <small><span class="sh-pill <?php echo $st['cls']; ?>"><?php echo (int) $p['stock_quantity']; ?> left</span> <?php echo store_e($p['runout']['text']); ?></small>
                                    </div>
                                    <form method="POST" action="supplier-products.php" class="sh-restock" data-once>
                                        <?php echo csrf_field(); ?>
                                        <input type="hidden" name="action" value="restock">
                                        <input type="hidden" name="product_id" value="<?php echo (int) $p['id']; ?>">
                                        <input type="hidden" name="return" value="supplier-dashboard.php">
                                        <label class="st-sr" for="add-<?php echo (int) $p['id']; ?>">Units to add to <?php echo store_e($p['name']); ?></label>
                                        <input type="number" id="add-<?php echo (int) $p['id']; ?>" name="add" min="1" max="<?php echo SELLER_MAX_STOCK; ?>" step="1" value="20" required>
                                        <button type="submit" class="st-btn st-btn-sm st-btn-outline" title="Add these units to the stock"><i class="fas fa-plus"></i> Add</button>
                                    </form>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </section>

                    <section class="st-card" aria-labelledby="revTitle">
                        <h2 id="revTitle"><i class="fas fa-star" style="color:#f59e0b"></i> Latest reviews</h2>
                        <?php if (!$reviews): ?>
                            <p class="bd-empty">No reviews yet. Buyers can review a product after it is delivered.</p>
                        <?php else: ?>
                            <?php foreach ($reviews as $r): ?>
                                <div class="sh-review">
                                    <div><?php echo store_stars($r['rating']); ?> <strong style="font-size:.88rem"><?php echo store_e($r['title'] !== '' && $r['title'] !== null ? $r['title'] : 'Rated ' . (int) $r['rating'] . ' of 5'); ?></strong></div>
                                    <small><?php echo store_e(sh_short_name($r['reviewer'])); ?> on <a href="product.php?id=<?php echo (int) $r['product_id']; ?>#reviews"><?php echo store_e($r['product_name']); ?></a> &middot; <?php echo date('j M Y', strtotime($r['created_at'])); ?></small>
                                    <?php if (trim((string) $r['body']) !== ''): ?>
                                        <p><?php echo store_e(mb_strimwidth(trim((string) $r['body']), 0, 160, '…')); ?></p>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </section>

                    <section class="st-card" aria-labelledby="toolsTitle">
                        <h2 id="toolsTitle"><i class="fas fa-toolbox"></i> Tools</h2>
                        <div class="sh-tools">
                            <a href="supplier-products.php"><i class="fas fa-pen-to-square"></i> Edit stock &amp; prices</a>
                            <a href="supplier-import.php"><i class="fas fa-file-import"></i> Import products (CSV)</a>
                            <a href="supplier-import.php?export=1"><i class="fas fa-file-export"></i> Export products (CSV)</a>
                            <a href="supplier-export-excel.php"><i class="fas fa-file-excel" style="color:#16a34a"></i> Excel workbook (.xlsx)</a>
                            <a href="supplier-export-products-pdf.php" target="_blank" rel="noopener"><i class="fas fa-file-pdf"></i> Products report (PDF)</a>
                            <a href="supplier-export-orders-csv.php"><i class="fas fa-file-csv"></i> Orders (CSV)</a>
                            <a href="supplier-export-orders-pdf.php" target="_blank" rel="noopener"><i class="fas fa-file-pdf"></i> Orders report (PDF)</a>
                            <a href="supplier-analytics.php"><i class="fas fa-chart-line"></i> Analytics</a>
                            <a href="supplier-profile.php"><i class="fas fa-address-card"></i> Store profile</a>
                        </div>
                        <?php if ($has_address): ?>
                            <p class="sh-muted" style="margin:.85rem 0 0"><i class="fas fa-warehouse"></i> Ships from: <?php echo store_e(preg_replace('/\s+/', ' ', trim($profile['address']))); ?> &middot; <?php echo store_e($profile['phone']); ?></p>
                        <?php endif; ?>
                    </section>
                </div>
            </div>
        </div>
    </main>

    <?php include 'includes/footer.php'; ?>
</body>
</html>
