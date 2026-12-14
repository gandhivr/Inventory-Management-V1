<?php
/**
 * Seller (supplier) helpers
 * -------------------------
 * Shared by the Seller Hub, the seller's orders page, the stock & price editor, the CSV import,
 * the packing slip and update-order-status.php, so every seller page uses the same rules for:
 *
 *  - which order status changes a seller may make (one step forward at a time);
 *  - what counts as a sale (orders that are not cancelled; only the seller's own items);
 *  - the product limits (same as the Add Product form).
 */
require_once __DIR__ . '/store.php';
require_once __DIR__ . '/orders.php';

if (!defined('SELLER_MAX_PRICE')) {
    define('SELLER_MAX_PRICE', 10000000);   // ₹1 crore; products.price is DECIMAL(10,2)
    define('SELLER_MAX_STOCK', 1000000);
    define('SELLER_NAME_MAX', 100);          // products.name is VARCHAR(100)
    define('SELLER_LOW_STOCK', 10);          // same as store_stock(): below 10 shows "Only N left"
}

/** Stop unless a supplier is signed in. */
function seller_require_login()
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    if (empty($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'supplier') {
        header('Location: login.php');
        exit();
    }
    return (int) $_SESSION['user_id'];
}

/** The seller's store name and address details (company name falls back to the username). */
function seller_profile(PDO $pdo, $seller_id)
{
    $stmt = $pdo->prepare("SELECT u.username, u.name, COALESCE(NULLIF(sp.company_name, ''), u.username) AS store_name,
                                  COALESCE(sp.address, '') AS address, COALESCE(sp.phone, '') AS phone,
                                  COALESCE(sp.approval_status, 'approved') AS approval_status, COALESCE(sp.review_note, '') AS review_note
                           FROM users u LEFT JOIN supplier_profile sp ON sp.user_id = u.id WHERE u.id = ?
                           ORDER BY sp.id DESC LIMIT 1");
    $stmt->execute([(int) $seller_id]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: ['username' => '', 'name' => '', 'store_name' => 'My store', 'address' => '', 'phone' => '',
                                              'approval_status' => 'approved', 'review_note' => ''];
}

/** An empty or missing status is treated as 'pending' (old rows from before the status fix). */
function seller_status($status)
{
    $status = (string) $status;
    return in_array($status, order_statuses(), true) ? $status : 'pending';
}

/**
 * The buttons a seller gets for an order in $status, in the order they are shown.
 * Each entry: status to set, button text, icon, style (primary | danger).
 * A seller moves an order one step forward at a time and may cancel it before it ships.
 */
function seller_next_steps($status)
{
    switch (seller_status($status)) {
        case 'pending':
            return [
                ['status' => 'processing', 'label' => 'Confirm order', 'icon' => 'fa-check', 'style' => 'primary'],
                ['status' => 'cancelled', 'label' => 'Cancel', 'icon' => 'fa-ban', 'style' => 'danger'],
            ];
        case 'processing':
            return [
                ['status' => 'shipped', 'label' => 'Mark shipped', 'icon' => 'fa-truck-fast', 'style' => 'primary'],
                ['status' => 'cancelled', 'label' => 'Cancel', 'icon' => 'fa-ban', 'style' => 'danger'],
            ];
        case 'shipped':
            return [
                ['status' => 'completed', 'label' => 'Mark delivered', 'icon' => 'fa-circle-check', 'style' => 'primary'],
            ];
        default: // completed, cancelled: nothing left for the seller to do
            return [];
    }
}

/** True when a seller may change an order from $old to $new. */
function seller_can_set($old, $new)
{
    foreach (seller_next_steps($old) as $step) {
        if ($step['status'] === $new) {
            return true;
        }
    }
    return false;
}

/**
 * How many items in the order belong to other sellers. A seller may not cancel an order that
 * also has other sellers' items (that would cancel their sales too); the admin can.
 */
function seller_other_items(PDO $pdo, $order_id, $seller_id)
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM order_items oi JOIN products p ON p.id = oi.product_id
                           WHERE oi.order_id = ? AND p.supplier_id <> ?');
    $stmt->execute([(int) $order_id, (int) $seller_id]);
    return (int) $stmt->fetchColumn();
}

/**
 * Accept a "go back to this page" value only for the seller / order pages
 * (prevents open redirects). Returns null when it is not allowed.
 */
function seller_safe_return($url)
{
    if (!is_string($url) || $url === '') {
        return null;
    }
    if (preg_match('~^(supplier-orders|supplier-dashboard|supplier-products|order-details)\.php(\?[A-Za-z0-9_\-.%=&+]*)?(#[A-Za-z0-9_\-]+)?$~', $url)) {
        return $url;
    }
    return null;
}

/**
 * Status buttons for one order (forms that post to update-order-status.php).
 * $mixed = the order also has other sellers' items, so Cancel is left out.
 */
function seller_action_buttons($order_id, $status, $mixed, $return_url,
                                $primary_class = 'st-btn st-btn-sm st-btn-primary', $danger_class = 'st-btn st-btn-sm st-btn-danger')
{
    $html = '';
    foreach (seller_next_steps($status) as $step) {
        if ($step['status'] === 'cancelled' && $mixed) {
            continue;
        }
        $confirm = $step['status'] === 'cancelled'
            ? ' data-confirm="Cancel order #' . (int) $order_id . '? The items go back into stock and the buyer sees the order as cancelled."'
            : '';
        $cls = $step['style'] === 'danger' ? $danger_class : $primary_class;
        $html .= '<form method="POST" action="update-order-status.php" class="so-action" data-once' . $confirm . '>'
            . csrf_field()
            . '<input type="hidden" name="order_id" value="' . (int) $order_id . '">'
            . '<input type="hidden" name="status" value="' . store_e($step['status']) . '">'
            . '<input type="hidden" name="return" value="' . store_e($return_url) . '">'
            . '<button type="submit" class="' . $cls . '"><i class="fas ' . $step['icon'] . '" aria-hidden="true"></i> '
            . store_e($step['label']) . '</button></form>';
    }
    return $html;
}

/** SQL condition for "this order counts as a sale" (not cancelled; empty status = pending). */
function seller_sale_sql($alias = 'o')
{
    return "COALESCE($alias.status, '') <> 'cancelled'";
}

/**
 * Daily sales of the seller's own items for the last $days days (today included).
 * Returns a list of ['date' => 'Y-m-d', 'amount' => float, 'orders' => int, 'units' => int],
 * one entry per day, oldest first, with zero days filled in.
 * The dates come from the database clock so they match created_at.
 */
function seller_daily_sales(PDO $pdo, $seller_id, $days = 30)
{
    $days = max(1, (int) $days);
    $today = (string) $pdo->query('SELECT CURDATE()')->fetchColumn();
    $stmt = $pdo->prepare("SELECT DATE(o.created_at) AS d, SUM(oi.price * oi.quantity) AS amount,
                                  COUNT(DISTINCT o.id) AS orders, SUM(oi.quantity) AS units
                           FROM orders o
                           JOIN order_items oi ON oi.order_id = o.id
                           JOIN products p ON p.id = oi.product_id
                           WHERE p.supplier_id = ? AND " . seller_sale_sql() . "
                             AND o.created_at >= CURDATE() - INTERVAL " . ($days - 1) . " DAY
                           GROUP BY DATE(o.created_at)");
    $stmt->execute([(int) $seller_id]);
    $by_day = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $by_day[$row['d']] = $row;
    }
    $out = [];
    $day = new DateTime($today);
    $day->modify('-' . ($days - 1) . ' days');
    for ($i = 0; $i < $days; $i++) {
        $key = $day->format('Y-m-d');
        $row = $by_day[$key] ?? null;
        $out[] = [
            'date' => $key,
            'amount' => $row ? round((float) $row['amount'], 2) : 0.0,
            'orders' => $row ? (int) $row['orders'] : 0,
            'units' => $row ? (int) $row['units'] : 0,
        ];
        $day->modify('+1 day');
    }
    return $out;
}

/** Units of each of the seller's products sold in the last $days days (product id => units). */
function seller_units_sold(PDO $pdo, $seller_id, $days = 30)
{
    $stmt = $pdo->prepare("SELECT oi.product_id, SUM(oi.quantity) AS units
                           FROM orders o
                           JOIN order_items oi ON oi.order_id = o.id
                           JOIN products p ON p.id = oi.product_id
                           WHERE p.supplier_id = ? AND " . seller_sale_sql() . "
                             AND o.created_at >= CURDATE() - INTERVAL " . (max(1, (int) $days) - 1) . " DAY
                           GROUP BY oi.product_id");
    $stmt->execute([(int) $seller_id]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[(int) $row['product_id']] = (int) $row['units'];
    }
    return $out;
}

/**
 * "Runs out in about N days" from the stock and the units sold in the last 30 days.
 * Returns ['days' => int|null, 'text' => short text].
 */
function seller_runout($stock, $units_30d)
{
    $stock = (int) $stock;
    $units_30d = (int) $units_30d;
    if ($stock <= 0) {
        return ['days' => 0, 'text' => 'Out of stock now'];
    }
    if ($units_30d <= 0) {
        return ['days' => null, 'text' => 'No sales in the last 30 days'];
    }
    $days = (int) floor($stock / ($units_30d / 30));
    if ($days < 1) {
        return ['days' => 0, 'text' => 'Likely to run out today'];
    }
    if ($days > 365) {
        return ['days' => $days, 'text' => 'Enough for over a year'];
    }
    return ['days' => $days, 'text' => 'Runs out in about ' . $days . ' ' . ($days === 1 ? 'day' : 'days')];
}

/**
 * Check a price typed by the seller ("1299", "1,299.50", "₹ 499").
 * Returns [float price, null] or [null, error text].
 */
function seller_parse_price($raw)
{
    $clean = str_replace(['₹', ' ', "\xC2\xA0"], '', trim((string) $raw));
    $clean = preg_replace('/^(rs\.?|inr)/i', '', $clean);
    if (preg_match('/^\d+,\d{1,2}$/', $clean)) {
        $clean = str_replace(',', '.', $clean);   // "49,50" written with a decimal comma
    } elseif (preg_match('/^\d{1,3}(,\d{2,3})+(\.\d{1,2})?$/', $clean)) {
        $clean = str_replace(',', '', $clean);    // "1,299.50" or Indian grouping "1,00,000"
    }
    if ($clean === '' || !preg_match('/^\d+(\.\d{1,2})?$/', $clean)) {
        return [null, 'Price must be a number like 499 or 1299.50'];
    }
    $price = (float) $clean;
    if ($price <= 0) {
        return [null, 'Price must be more than ₹0'];
    }
    if ($price > SELLER_MAX_PRICE) {
        return [null, 'Price can be at most ' . store_money(SELLER_MAX_PRICE)];
    }
    return [round($price, 2), null];
}

/** Check a stock number. Returns [int stock, null] or [null, error text]. */
function seller_parse_stock($raw)
{
    $clean = str_replace([' ', "\xC2\xA0"], '', trim((string) $raw));
    if (preg_match('/^\d{1,3}(,\d{2,3})+$/', $clean)) {
        $clean = str_replace(',', '', $clean);    // "1,000" or "1,00,000"
    }
    if ($clean === '' || !preg_match('/^\d+$/', $clean)) {
        return [null, 'Stock must be a whole number (0 or more)'];
    }
    $stock = (int) $clean;
    if ($stock > SELLER_MAX_STOCK) {
        return [null, 'Stock can be at most ' . number_format(SELLER_MAX_STOCK)];
    }
    return [$stock, null];
}

/** <link>/<script> tags for the seller pages (after store_head_assets()). */
function seller_head_assets()
{
    ?>
    <link rel="stylesheet" href="css/store-seller.css?v=3">
    <script src="js/store-seller.js?v=1" defer></script>
    <?php
}
