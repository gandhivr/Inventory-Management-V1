<?php
/**
 * Packing slip (printable)
 * - A seller sees only their own items in the order (one slip)
 * - The admin sees every item, one slip per seller (each slip prints on its own page)
 * - Buyers can't open it
 * Shows where to ship, the items with tick boxes, and a clear warning when the order is cancelled.
 */
session_start();
require_once 'config/database.php';
require_once 'includes/address-helpers.php';
require_once 'includes/seller.php';

if (empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit();
}
$role = $_SESSION['role'] ?? '';
$user_id = (int) $_SESSION['user_id'];
$order_id = isset($_GET['order_id']) && is_scalar($_GET['order_id']) ? (int) $_GET['order_id'] : 0;

if ($role !== 'supplier' && $role !== 'admin') {
    header('Location: ' . ($order_id > 0 ? 'order-details.php?id=' . $order_id : 'index.php'));
    exit();
}
$back = $role === 'admin' ? 'order-details.php?id=' . $order_id : 'supplier-orders.php';

ensureOrderShippingColumns($pdo);
$stmt = $pdo->prepare("SELECT o.id, o.status, o.created_at, o.delivery_notes,
                              COALESCE(NULLIF(o.shipping_name, ''), NULLIF(u.name, ''), u.username) AS ship_name,
                              COALESCE(NULLIF(o.shipping_phone, ''), (SELECT bp.phone FROM buyer_profile bp WHERE bp.user_id = u.id LIMIT 1), '') AS ship_phone,
                              COALESCE(NULLIF(o.shipping_address, ''), (SELECT bp.address FROM buyer_profile bp WHERE bp.user_id = u.id LIMIT 1), '') AS ship_address
                       FROM orders o JOIN users u ON u.id = o.user_id WHERE o.id = ?");
$stmt->execute([$order_id]);
$order = $stmt->fetch(PDO::FETCH_ASSOC);

$sql = "SELECT oi.product_id, oi.quantity, p.name, p.supplier_id,
               COALESCE(NULLIF(sp.company_name, ''), u.username) AS store_name,
               COALESCE(sp.address, '') AS store_address, COALESCE(sp.phone, '') AS store_phone
        FROM order_items oi
        JOIN products p ON p.id = oi.product_id
        JOIN users u ON u.id = p.supplier_id
        LEFT JOIN supplier_profile sp ON sp.user_id = u.id
        WHERE oi.order_id = ?" . ($role === 'supplier' ? ' AND p.supplier_id = ?' : '') . "
        ORDER BY store_name, p.supplier_id, oi.id";
$stmt = $pdo->prepare($sql);
$stmt->execute($role === 'supplier' ? [$order_id, $user_id] : [$order_id]);
$items = $stmt->fetchAll(PDO::FETCH_ASSOC);

if (!$order || !$items) {
    // Not found, or (for a seller) no items of theirs in this order
    header('Location: ' . ($role === 'admin' ? 'admin-orders.php' : 'supplier-orders.php?error=' . rawurlencode('That order was not found.')));
    exit();
}

// One slip per seller
$slips = [];
foreach ($items as $it) {
    $sid = (int) $it['supplier_id'];
    if (!isset($slips[$sid])) {
        $slips[$sid] = ['store' => $it['store_name'], 'address' => $it['store_address'], 'phone' => $it['store_phone'], 'items' => [], 'units' => 0];
    }
    $slips[$sid]['items'][] = $it;
    $slips[$sid]['units'] += (int) $it['quantity'];
}

$status = seller_status($order['status']);
$cancelled = $status === 'cancelled';
$printed = (string) $pdo->query("SELECT DATE_FORMAT(NOW(), '%e %b %Y, %l:%i %p')")->fetchColumn();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title>Packing slip - Order #<?php echo (int) $order['id']; ?></title>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <link rel="stylesheet" href="css/store.css?v=6">
    <link rel="stylesheet" href="css/store-seller.css?v=3">
</head>
<body class="ps-body">
    <div class="ps-bar">
        <a href="<?php echo store_e($back); ?>" class="st-btn st-btn-outline"><i class="fas fa-arrow-left"></i> Back</a>
        <button type="button" class="st-btn st-btn-primary" onclick="window.print()"><i class="fas fa-print"></i> Print</button>
    </div>

    <?php foreach ($slips as $slip): ?>
        <section class="ps-sheet" aria-label="Packing slip from <?php echo store_e($slip['store']); ?>">
            <div class="ps-top">
                <div>
                    <h1>Packing slip</h1>
                    <div style="margin-top:.25rem;color:#334155"><?php echo store_e($slip['store']); ?></div>
                </div>
                <div class="meta">
                    <strong>Order #<?php echo (int) $order['id']; ?></strong><br>
                    Placed <?php echo date('j M Y, g:i A', strtotime($order['created_at'])); ?><br>
                    Status: <?php echo store_e(order_status_info($status)['badge']); ?><br>
                    <span style="color:#64748b">Printed <?php echo store_e(trim($printed)); ?></span>
                </div>
            </div>

            <?php if ($cancelled): ?>
                <p class="ps-cancel">ORDER CANCELLED &ndash; DO NOT SHIP</p>
            <?php endif; ?>

            <div class="ps-addr">
                <div class="to">
                    <h2>Ship to</h2>
                    <p><strong><?php echo store_e($order['ship_name']); ?></strong><br>
                        <?php echo trim((string) $order['ship_address']) !== '' ? nl2br(store_e(trim((string) $order['ship_address'])), false) : 'No delivery address given'; ?>
                        <?php if (trim((string) $order['ship_phone']) !== ''): ?><br>Phone: <?php echo store_e($order['ship_phone']); ?><?php endif; ?></p>
                </div>
                <div>
                    <h2>From</h2>
                    <p><strong><?php echo store_e($slip['store']); ?></strong><br>
                        <?php echo trim($slip['address']) !== '' ? nl2br(store_e(trim($slip['address'])), false) : 'Dispatch address not set (Store Profile)'; ?>
                        <?php if (trim($slip['phone']) !== ''): ?><br>Phone: <?php echo store_e($slip['phone']); ?><?php endif; ?></p>
                </div>
            </div>

            <table class="ps-items">
                <thead>
                    <tr><th class="ps-box">Packed</th><th>Item</th><th class="ps-qty">Qty</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($slip['items'] as $it): ?>
                        <tr>
                            <td class="ps-box"><span aria-hidden="true"></span></td>
                            <td><?php echo store_e($it['name']); ?><br><small style="color:#64748b">Product #<?php echo (int) $it['product_id']; ?></small></td>
                            <td class="ps-qty"><?php echo (int) $it['quantity']; ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr><td></td><td>Total items</td><td class="ps-qty"><?php echo $slip['units']; ?></td></tr>
                </tfoot>
            </table>

            <?php if (trim((string) $order['delivery_notes']) !== ''): ?>
                <div class="ps-note"><strong>Delivery note from the buyer:</strong> <?php echo store_e($order['delivery_notes']); ?></div>
            <?php endif; ?>
            <?php if (count($slips) === 1 && $role === 'supplier' && seller_other_items($pdo, $order_id, $user_id) > 0): ?>
                <div class="ps-note">This order also has items from other sellers. They ship separately.</div>
            <?php endif; ?>

            <div class="ps-foot">
                <div class="sign">Packed by</div>
                <div class="sign">Checked by</div>
            </div>
        </section>
    <?php endforeach; ?>
</body>
</html>
