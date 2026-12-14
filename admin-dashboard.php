<?php
// Admin dashboard: the whole marketplace at a glance.
// Numbers: "sales booked" = every order except cancelled ones; "delivered" = completed orders
// (buyers pay on delivery, so that is money actually received). Same rules as the Seller Hub.
require_once 'config/database.php';
require_once 'includes/admin.php';
require_once 'includes/orders.php';

$admin_id = admin_require_login();

$SALE = "o.status <> 'cancelled'";
$load_error = false;

$kpi = ['to_handle' => 0, 'pending' => 0, 'processing' => 0, 'shipped' => 0, 'sellers_waiting' => 0,
        'live' => 0, 'hidden' => 0, 'out' => 0, 'low' => 0, 'buyers' => 0, 'sellers' => 0, 'new_users' => 0, 'inactive' => 0];
$sales = ['amount' => 0.0, 'orders' => 0, 'units' => 0, 'prev' => 0.0, 'delivered' => 0.0];
$daily = [];
$waiting_orders = [];
$top_sellers = [];
$pending_sellers = [];
$activity = [];
$stale_orders = 0;

try {
    // ---- Orders ----
    foreach ($pdo->query("SELECT status, COUNT(*) AS n FROM orders GROUP BY status") as $row) {
        if (isset($kpi[$row['status']])) {
            $kpi[$row['status']] = (int) $row['n'];
        }
    }
    $kpi['to_handle'] = $kpi['pending'] + $kpi['processing'];
    $stale_orders = (int) $pdo->query("SELECT COUNT(*) FROM orders WHERE status IN ('pending','processing') AND created_at < NOW() - INTERVAL 2 DAY")->fetchColumn();

    // ---- Sales: last 30 days (today included) and the 30 days before ----
    $row = $pdo->query("SELECT COALESCE(SUM(oi.price * oi.quantity), 0) AS amount, COUNT(DISTINCT o.id) AS orders, COALESCE(SUM(oi.quantity), 0) AS units
                        FROM orders o JOIN order_items oi ON oi.order_id = o.id
                        WHERE $SALE AND o.created_at >= CURDATE() - INTERVAL 29 DAY")->fetch(PDO::FETCH_ASSOC);
    $sales['amount'] = (float) $row['amount'];
    $sales['orders'] = (int) $row['orders'];
    $sales['units'] = (int) $row['units'];
    $sales['prev'] = (float) $pdo->query("SELECT COALESCE(SUM(o.total_amount), 0) FROM orders o
                                           WHERE $SALE AND o.created_at >= CURDATE() - INTERVAL 59 DAY AND o.created_at < CURDATE() - INTERVAL 29 DAY")->fetchColumn();
    $sales['delivered'] = (float) $pdo->query("SELECT COALESCE(SUM(o.total_amount), 0) FROM orders o
                                                WHERE o.status = 'completed' AND o.created_at >= CURDATE() - INTERVAL 29 DAY")->fetchColumn();

    $today = (string) $pdo->query('SELECT CURDATE()')->fetchColumn();
    $by_day = [];
    foreach ($pdo->query("SELECT DATE(o.created_at) AS d, SUM(oi.price * oi.quantity) AS amount, COUNT(DISTINCT o.id) AS orders, SUM(oi.quantity) AS units
                          FROM orders o JOIN order_items oi ON oi.order_id = o.id
                          WHERE $SALE AND o.created_at >= CURDATE() - INTERVAL 29 DAY
                          GROUP BY DATE(o.created_at)") as $r) {
        $by_day[$r['d']] = $r;
    }
    $day = new DateTime($today);
    $day->modify('-29 days');
    for ($i = 0; $i < 30; $i++) {
        $key = $day->format('Y-m-d');
        $r = $by_day[$key] ?? null;
        $daily[] = ['date' => $key, 'amount' => $r ? round((float) $r['amount'], 2) : 0.0,
                    'orders' => $r ? (int) $r['orders'] : 0, 'units' => $r ? (int) $r['units'] : 0];
        $day->modify('+1 day');
    }

    // ---- Products ----
    $row = $pdo->query("SELECT
            SUM(CASE WHEN " . STORE_VISIBLE_SQL . " THEN 1 ELSE 0 END) AS live,
            SUM(CASE WHEN " . STORE_VISIBLE_SQL . " AND p.stock_quantity <= 0 THEN 1 ELSE 0 END) AS out_of_stock,
            SUM(CASE WHEN " . STORE_VISIBLE_SQL . " AND p.stock_quantity > 0 AND p.stock_quantity < 10 THEN 1 ELSE 0 END) AS low,
            SUM(CASE WHEN COALESCE(p.is_deleted, 0) = 0 AND p.is_hidden = 1 THEN 1 ELSE 0 END) AS hidden
        FROM products p JOIN users u ON u.id = p.supplier_id")->fetch(PDO::FETCH_ASSOC);
    $kpi['live'] = (int) $row['live'];
    $kpi['out'] = (int) $row['out_of_stock'];
    $kpi['low'] = (int) $row['low'];
    $kpi['hidden'] = (int) $row['hidden'];

    // ---- People ----
    $row = $pdo->query("SELECT SUM(role = 'buyer' AND status = 'active') AS buyers, SUM(role = 'supplier' AND status = 'active') AS sellers,
                               SUM(role = 'buyer' AND created_at >= NOW() - INTERVAL 7 DAY) AS new_users, SUM(status IS NULL OR status <> 'active') AS inactive
                        FROM users")->fetch(PDO::FETCH_ASSOC);
    $kpi['buyers'] = (int) $row['buyers'];
    $kpi['sellers'] = (int) $row['sellers'];
    $kpi['new_users'] = (int) $row['new_users'];
    $kpi['inactive'] = (int) $row['inactive'];
    $kpi['sellers_waiting'] = admin_pending_seller_count($pdo);

    // ---- Lists ----
    $waiting_orders = $pdo->query("
        SELECT o.id, o.status, o.total_amount, o.created_at,
               COALESCE(NULLIF(o.shipping_name, ''), u.username) AS buyer,
               (SELECT COALESCE(SUM(oi.quantity), 0) FROM order_items oi WHERE oi.order_id = o.id) AS units
        FROM orders o JOIN users u ON u.id = o.user_id
        WHERE o.status IN ('pending', 'processing')
        ORDER BY o.created_at ASC, o.id ASC
        LIMIT 6
    ")->fetchAll(PDO::FETCH_ASSOC);

    $top_sellers = $pdo->query("
        SELECT u.id, COALESCE(NULLIF(sp.company_name, ''), u.username) AS store_name,
               SUM(oi.price * oi.quantity) AS amount, COUNT(DISTINCT o.id) AS orders, SUM(oi.quantity) AS units
        FROM orders o
        JOIN order_items oi ON oi.order_id = o.id
        JOIN products p ON p.id = oi.product_id
        JOIN users u ON u.id = p.supplier_id
        LEFT JOIN supplier_profile sp ON sp.user_id = u.id
        WHERE $SALE AND o.created_at >= CURDATE() - INTERVAL 29 DAY
        GROUP BY u.id, store_name
        ORDER BY amount DESC
        LIMIT 5
    ")->fetchAll(PDO::FETCH_ASSOC);

    $pending_sellers = $pdo->query("
        SELECT u.id, u.username, u.created_at, COALESCE(NULLIF(sp.company_name, ''), u.username) AS store_name,
               (SELECT COUNT(*) FROM products p WHERE p.supplier_id = u.id AND COALESCE(p.is_deleted, 0) = 0) AS products
        FROM users u JOIN supplier_profile sp ON sp.user_id = u.id
        WHERE u.role = 'supplier' AND u.status = 'active' AND sp.approval_status = 'pending'
        ORDER BY u.created_at ASC
        LIMIT 5
    ")->fetchAll(PDO::FETCH_ASSOC);

    $activity = $pdo->query("SELECT * FROM activity_log ORDER BY created_at DESC, id DESC LIMIT 7")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('admin-dashboard: ' . $e->getMessage());
    $load_error = true;
}

$delta = null;
if ($sales['prev'] > 0) {
    $delta = (int) round(($sales['amount'] - $sales['prev']) / $sales['prev'] * 100);
}
$chart_data = array_map(function ($d) {
    return ['d' => $d['date'], 'v' => $d['amount'], 'o' => $d['orders'], 'u' => $d['units']];
}, $daily);
$top_max = $top_sellers ? max(array_map('floatval', array_column($top_sellers, 'amount'))) : 0;

/** "waiting 3 days" for an order that has not moved on yet. */
function ad_waiting($created_at)
{
    $hours = (time() - strtotime((string) $created_at)) / 3600;
    if ($hours < 1) {
        return 'just now';
    }
    if ($hours < 48) {
        return 'waiting ' . (int) floor($hours) . ' h';
    }
    return 'waiting ' . (int) floor($hours / 24) . ' days';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin dashboard - ProStock</title>
    <?php store_head_assets(); ?>
    <?php admin_head_assets(); ?>
</head>
<body class="st-page">
    <a class="st-skip" href="#main">Skip to content</a>
    <?php include 'includes/navbar.php'; ?>

    <main id="main" class="st-main">
        <div class="st-container">
            <div class="st-page-head">
                <div>
                    <h1>Admin dashboard</h1>
                    <p><i class="fas fa-shield-halved"></i> The whole marketplace at a glance: sales, orders, stores and products</p>
                </div>
                <div class="sh-actions">
                    <?php if ($kpi['sellers_waiting'] > 0): ?>
                        <a href="admin-sellers.php?tab=pending" class="st-btn st-btn-primary"><i class="fas fa-store"></i> Review <?php echo $kpi['sellers_waiting']; ?> store<?php echo $kpi['sellers_waiting'] === 1 ? '' : 's'; ?></a>
                    <?php endif; ?>
                    <a href="reports.php" class="st-btn st-btn-outline"><i class="fas fa-file-lines"></i> Reports</a>
                    <a href="index.php" class="st-btn st-btn-outline"><i class="fas fa-eye"></i> View shop</a>
                </div>
            </div>

            <?php store_flash(); ?>
            <?php if ($load_error): ?>
                <div class="st-alert st-alert-error" role="alert"><i class="fas fa-circle-exclamation"></i><span>Some numbers could not be loaded. If you just updated the site, run <code>database/phase4-admin.sql</code> in phpMyAdmin.</span></div>
            <?php endif; ?>

            <div class="bd-stats ad-stats">
                <a class="bd-stat" href="admin-orders.php">
                    <i class="fas fa-clipboard-list tone-1"></i>
                    <div><strong><?php echo $kpi['to_handle']; ?></strong><span>Orders to handle</span>
                        <small><?php echo $kpi['pending']; ?> new &middot; <?php echo $kpi['processing']; ?> packing &middot; <?php echo $kpi['shipped']; ?> on the way</small></div>
                </a>
                <a class="bd-stat" href="admin-sellers.php?tab=pending">
                    <i class="fas fa-store tone-2"></i>
                    <div><strong><?php echo $kpi['sellers_waiting']; ?></strong><span>Stores to review</span>
                        <small><?php echo $kpi['sellers']; ?> active sellers</small></div>
                </a>
                <a class="bd-stat" href="manage-products.php">
                    <i class="fas fa-boxes-stacked tone-3"></i>
                    <div><strong><?php echo $kpi['live']; ?></strong><span>Products for sale</span>
                        <small><?php echo $kpi['out']; ?> sold out &middot; <?php echo $kpi['hidden']; ?> hidden</small></div>
                </a>
                <a class="bd-stat" href="manage-users.php">
                    <i class="fas fa-users tone-4"></i>
                    <div><strong><?php echo $kpi['buyers']; ?></strong><span>Active buyers</span>
                        <small><?php echo $kpi['new_users']; ?> joined this week</small></div>
                </a>
            </div>

            <div class="sh-grid">
                <div>
                    <section class="st-card" aria-labelledby="salesTitle">
                        <div class="sh-hero">
                            <div>
                                <h2 id="salesTitle" class="sh-hero-label">Sales booked in the last 30 days</h2>
                                <div class="sh-hero-value"><?php echo store_money($sales['amount']); ?></div>
                                <div class="sh-hero-sub">
                                    <?php echo $sales['orders']; ?> <?php echo $sales['orders'] === 1 ? 'order' : 'orders'; ?> &middot;
                                    <?php echo $sales['units']; ?> <?php echo $sales['units'] === 1 ? 'item' : 'items'; ?> &middot; cancelled orders not counted
                                    <br><strong><?php echo store_money($sales['delivered']); ?></strong> of it delivered and paid (pay on delivery)
                                </div>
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

                    <section class="st-card" aria-labelledby="ordersTitle">
                        <div class="st-card-head">
                            <h2 id="ordersTitle"><i class="fas fa-clipboard-list"></i> Orders waiting</h2>
                            <a class="st-more" href="admin-orders.php">All orders <i class="fas fa-arrow-right"></i></a>
                        </div>
                        <?php if (!$waiting_orders): ?>
                            <p class="bd-empty">No orders are waiting. New and packing orders appear here, oldest first.</p>
                        <?php else: ?>
                            <?php foreach ($waiting_orders as $o): $oid = (int) $o['id']; ?>
                                <div class="sh-order">
                                    <div class="sh-order-main">
                                        <strong><a href="order-details.php?id=<?php echo $oid; ?>">Order #<?php echo $oid; ?></a></strong>
                                        <small><?php echo date('j M, g:i A', strtotime($o['created_at'])); ?> &middot; <?php echo store_e(mb_strimwidth((string) $o['buyer'], 0, 28, '…')); ?> &middot; <?php echo (int) $o['units']; ?> <?php echo (int) $o['units'] === 1 ? 'item' : 'items'; ?> &middot; <?php echo store_money($o['total_amount']); ?>
                                            &middot; <span class="<?php echo (time() - strtotime($o['created_at'])) > 172800 ? 'ad-warn' : ''; ?>"><?php echo ad_waiting($o['created_at']); ?></span></small>
                                    </div>
                                    <?php echo order_status_badge($o['status']); ?>
                                    <div class="sh-order-actions">
                                        <a href="order-details.php?id=<?php echo $oid; ?>" class="st-btn st-btn-sm st-btn-outline"><i class="fas fa-eye"></i> Open</a>
                                        <a href="packing-slip.php?order_id=<?php echo $oid; ?>" class="st-btn st-btn-sm st-btn-outline" target="_blank" rel="noopener"><i class="fas fa-print"></i> Packing slips</a>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </section>

                    <section class="st-card" aria-labelledby="topTitle">
                        <div class="st-card-head">
                            <h2 id="topTitle"><i class="fas fa-trophy"></i> Top stores (30 days)</h2>
                            <a class="st-more" href="reports.php">Reports <i class="fas fa-arrow-right"></i></a>
                        </div>
                        <?php if (!$top_sellers): ?>
                            <p class="bd-empty">No sales in the last 30 days yet.</p>
                        <?php else: ?>
                            <?php foreach ($top_sellers as $s): ?>
                                <div class="sh-row">
                                    <span class="ad-avatar sm" aria-hidden="true"><?php echo store_e(mb_strtoupper(mb_substr($s['store_name'], 0, 1))); ?></span>
                                    <div class="sh-row-main">
                                        <span class="nm"><?php echo store_e($s['store_name']); ?></span>
                                        <div class="sh-meter" aria-hidden="true"><span style="width:<?php echo $top_max > 0 ? max(4, round((float) $s['amount'] / $top_max * 100)) : 0; ?>%"></span></div>
                                    </div>
                                    <div class="sh-row-side ad-row-side">
                                        <strong><?php echo store_money($s['amount']); ?></strong>
                                        <span class="sh-muted"><?php echo (int) $s['orders']; ?> <?php echo (int) $s['orders'] === 1 ? 'order' : 'orders'; ?> &middot; <?php echo (int) $s['units']; ?> sold</span>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </section>
                </div>

                <div>
                    <section class="st-card" aria-labelledby="storesTitle">
                        <div class="st-card-head">
                            <h2 id="storesTitle"><i class="fas fa-store"></i> Stores to review</h2>
                            <a class="st-more" href="admin-sellers.php">All sellers <i class="fas fa-arrow-right"></i></a>
                        </div>
                        <?php if (!$pending_sellers): ?>
                            <p class="bd-empty">No stores are waiting. New seller sign-ups appear here.</p>
                        <?php else: ?>
                            <?php foreach ($pending_sellers as $s): ?>
                                <div class="sh-row">
                                    <span class="ad-avatar sm" aria-hidden="true"><?php echo store_e(mb_strtoupper(mb_substr($s['store_name'], 0, 1))); ?></span>
                                    <div class="sh-row-main">
                                        <a class="nm" href="admin-sellers.php?tab=pending#seller-<?php echo (int) $s['id']; ?>"><?php echo store_e($s['store_name']); ?></a>
                                        <small class="sh-muted"><?php echo store_e($s['username']); ?> &middot; <?php echo (int) $s['products']; ?> product<?php echo (int) $s['products'] === 1 ? '' : 's'; ?> &middot; joined <?php echo store_e(admin_time_ago($s['created_at'])); ?></small>
                                    </div>
                                    <form method="POST" action="admin-sellers.php" data-once>
                                        <?php echo csrf_field(); ?>
                                        <input type="hidden" name="seller_id" value="<?php echo (int) $s['id']; ?>">
                                        <input type="hidden" name="decision" value="approve">
                                        <input type="hidden" name="return" value="admin-dashboard.php">
                                        <button type="submit" class="st-btn st-btn-sm st-btn-primary"><i class="fas fa-check"></i> Approve</button>
                                    </form>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </section>

                    <section class="st-card" aria-labelledby="attTitle">
                        <h2 id="attTitle"><i class="fas fa-bell"></i> Needs attention</h2>
                        <ul class="ad-attention">
                            <li class="<?php echo $stale_orders > 0 ? 'is-on' : ''; ?>">
                                <a href="admin-orders.php"><i class="fas fa-hourglass-half"></i> <span><strong><?php echo $stale_orders; ?></strong> order<?php echo $stale_orders === 1 ? '' : 's'; ?> waiting more than 2 days</span></a>
                            </li>
                            <li class="<?php echo $kpi['out'] > 0 ? 'is-on' : ''; ?>">
                                <a href="manage-products.php"><i class="fas fa-box-open"></i> <span><strong><?php echo $kpi['out']; ?></strong> product<?php echo $kpi['out'] === 1 ? '' : 's'; ?> sold out &middot; <?php echo $kpi['low']; ?> running low</span></a>
                            </li>
                            <li class="<?php echo $kpi['hidden'] > 0 ? 'is-on' : ''; ?>">
                                <a href="manage-products.php?visibility=hidden"><i class="fas fa-eye-slash"></i> <span><strong><?php echo $kpi['hidden']; ?></strong> hidden product<?php echo $kpi['hidden'] === 1 ? '' : 's'; ?></span></a>
                            </li>
                            <li class="<?php echo $kpi['inactive'] > 0 ? 'is-on' : ''; ?>">
                                <a href="manage-users.php?show_inactive=1"><i class="fas fa-user-slash"></i> <span><strong><?php echo $kpi['inactive']; ?></strong> inactive or blocked account<?php echo $kpi['inactive'] === 1 ? '' : 's'; ?></span></a>
                            </li>
                        </ul>
                    </section>

                    <section class="st-card" aria-labelledby="actTitle">
                        <div class="st-card-head">
                            <h2 id="actTitle"><i class="fas fa-clock-rotate-left"></i> Recent activity</h2>
                            <a class="st-more" href="admin-activity.php">Activity log <i class="fas fa-arrow-right"></i></a>
                        </div>
                        <?php if (!$activity): ?>
                            <p class="bd-empty">Nothing logged yet. Approvals, hidden products, order changes and sign-ins appear here.</p>
                        <?php else: ?>
                            <ol class="ad-mini-log">
                                <?php foreach ($activity as $a): ?>
                                    <li class="<?php echo $a['action'] === 'auth.login_failed' ? 'is-warn' : ''; ?>">
                                        <i class="fas <?php echo store_e(activity_icon($a['action'])); ?>" aria-hidden="true"></i>
                                        <div>
                                            <strong><?php echo store_e(activity_label($a['action'])); ?></strong>
                                            <?php if (trim((string) $a['details']) !== ''): ?><span><?php echo store_e(mb_strimwidth((string) $a['details'], 0, 70, '…')); ?></span><?php endif; ?>
                                            <small class="sh-muted"><?php echo $a['actor_name'] !== '' ? store_e($a['actor_name']) . ' &middot; ' : ''; ?><?php echo store_e(admin_time_ago($a['created_at'])); ?></small>
                                        </div>
                                    </li>
                                <?php endforeach; ?>
                            </ol>
                        <?php endif; ?>
                    </section>

                    <section class="st-card" aria-labelledby="toolsTitle">
                        <h2 id="toolsTitle"><i class="fas fa-toolbox"></i> Tools</h2>
                        <div class="sh-tools">
                            <a href="admin-sellers.php"><i class="fas fa-store"></i> Sellers &amp; approvals</a>
                            <a href="manage-users.php"><i class="fas fa-users"></i> Users</a>
                            <a href="manage-products.php"><i class="fas fa-boxes-stacked"></i> Products</a>
                            <a href="admin-orders.php"><i class="fas fa-bag-shopping"></i> Orders</a>
                            <a href="reports.php"><i class="fas fa-file-lines"></i> Reports</a>
                            <a href="analytics.php"><i class="fas fa-chart-pie"></i> Analytics</a>
                            <a href="export-reports-csv.php"><i class="fas fa-file-csv"></i> Reports (CSV)</a>
                            <a href="admin-activity.php"><i class="fas fa-clock-rotate-left"></i> Activity log</a>
                            <a href="admin-emails.php"><i class="fas fa-envelope"></i> Emails</a>
                        </div>
                    </section>
                </div>
            </div>
        </div>
    </main>

    <?php include 'includes/footer.php'; ?>
</body>
</html>
