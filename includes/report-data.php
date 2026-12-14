<?php
/**
 * Report data
 * -----------
 * Shared by the admin Reports page (reports.php) and its PDF / CSV / Excel exports, the admin
 * Analytics page and its exports, and the seller Analytics page and its exports. Every number on
 * those pages comes from the functions below, so a page and its export can never disagree.
 *
 * One set of rules everywhere:
 *  - Revenue      = money from DELIVERED orders: status 'completed' (buyers pay on delivery).
 *  - Sales booked = every order except cancelled ones (an empty status counts as pending).
 *  - A date range includes both days: created_at >= start AND created_at < end + 1 day.
 *    Dates from the URL must be real Y-m-d dates. "Today" comes from the database clock, the
 *    same clock that writes orders.created_at (PHP and MySQL can run in different time zones).
 *  - Order totals are summed once per order. Joining order_items first and then summing
 *    orders.total_amount would count each order once per item.
 *  - Item figures only count items of orders that qualify. The orders are filtered in the WHERE
 *    clause or in a subquery: a condition inside "LEFT JOIN orders o ON ... AND o.status = ..."
 *    only blanks the order columns and still lets the items of every order through.
 *  - A seller's figures only count the seller's own items (price x quantity), never the whole
 *    order total, because one order can contain items from several sellers.
 *
 * Prepared statements only. Sums use COALESCE, so an empty period gives 0 instead of NULL
 * (number_format(null) prints a "Deprecated" warning on PHP 8.1+).
 */

/** SQL condition: the order is delivered, so it counts as revenue. */
function report_revenue_sql($alias = 'o')
{
    return "$alias.status = 'completed'";
}

/** SQL condition: the order counts as a booked sale (anything except cancelled). */
function report_booked_sql($alias = 'o')
{
    return "COALESCE($alias.status, '') <> 'cancelled'";
}

/** SQL condition: the order was placed between two dates, both days included. Bind start, then end. */
function report_range_sql($alias = 'o')
{
    return "$alias.created_at >= ? AND $alias.created_at < DATE_ADD(?, INTERVAL 1 DAY)";
}

/**
 * The date-range condition, or "1 = 1" when there is no range (all time).
 * Adds the two dates to $params.
 */
function report_range_where($start, $end, array &$params, $alias = 'o')
{
    if ($start === null || $end === null) {
        return '1 = 1';
    }
    $params[] = $start;
    $params[] = $end;
    return report_range_sql($alias);
}

/** One COUNT column per order status, named <status><suffix> (e.g. completed_orders). */
function report_status_count_sql($alias = 'o', $suffix = '_orders')
{
    $columns = [];
    foreach (['completed', 'pending', 'processing', 'shipped', 'cancelled'] as $status) {
        // An empty status is treated as pending (same rule as the seller pages)
        $test = $status === 'pending'
            ? "COALESCE($alias.status, '') IN ('pending', '')"
            : "$alias.status = '$status'";
        $columns[] = "COUNT(CASE WHEN $test THEN 1 END) AS $status$suffix";
    }
    return implode(",\n            ", $columns);
}

/** " LIMIT n" for a positive limit, "" for no limit. */
function report_limit_sql($limit)
{
    return $limit ? ' LIMIT ' . max(1, (int) $limit) : '';
}

/** Run a prepared query and return all rows. */
function report_rows(PDO $pdo, $sql, array $params = [])
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** Run a prepared query and return the first row (empty array when there is none). */
function report_row(PDO $pdo, $sql, array $params = [])
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: [];
}

/* ------------------------------------------------------------------------------------------
 * Dates
 * ---------------------------------------------------------------------------------------- */

/** The value if it is a real date written exactly as Y-m-d (e.g. 2026-02-30 is refused), else null. */
function report_valid_date($value)
{
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        return null;
    }
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    return ($date !== false && $date->format('Y-m-d') === $value) ? $value : null;
}

/** Today's date (Y-m-d) by the database clock, which is the clock that writes created_at. */
function report_today(PDO $pdo)
{
    static $today = null;
    if ($today === null) {
        $today = report_valid_date((string) $pdo->query('SELECT CURDATE()')->fetchColumn()) ?? date('Y-m-d');
    }
    return $today;
}

/**
 * The report period from $_GET['start_date'] / $_GET['end_date'] as [start, end] (Y-m-d).
 * A missing or invalid start becomes today minus $default_days_back days; a missing or invalid
 * end becomes today. When start is after end the two are swapped.
 */
function report_dates(PDO $pdo, $default_days_back = 90)
{
    $today = report_today($pdo);
    $default_start = (new DateTime($today))->modify('-' . (int) $default_days_back . ' days')->format('Y-m-d');

    $start = report_valid_date($_GET['start_date'] ?? null) ?? $default_start;
    $end = report_valid_date($_GET['end_date'] ?? null) ?? $today;
    if ($start > $end) {
        [$start, $end] = [$end, $start];
    }
    return [$start, $end];
}

/** [start, end] for the last $months months up to today (end of month clamped like MySQL). */
function report_last_months(PDO $pdo, $months)
{
    $today = report_today($pdo);
    $start = report_row($pdo, 'SELECT DATE_SUB(?, INTERVAL ? MONTH) AS d', [$today, (int) $months])['d'] ?? $today;
    return [$start, $today];
}

/** [start, end] covering the last $months calendar months, this month included. */
function report_calendar_months(PDO $pdo, $months)
{
    $today = report_today($pdo);
    $start = (new DateTime($today))->modify('first day of this month')
        ->modify('-' . max(0, (int) $months - 1) . ' months')->format('Y-m-d');
    return [$start, $today];
}

/* ------------------------------------------------------------------------------------------
 * Admin reports (reports.php, admin-export-reports-pdf.php, export-reports-csv.php,
 * export-reports-excel.php)
 * ---------------------------------------------------------------------------------------- */

/** Summary with every key set to 0 (used when a query fails). */
function report_empty_summary()
{
    return [
        'total_orders' => 0, 'total_revenue' => 0, 'sales_booked' => 0, 'booked_orders' => 0,
        'avg_order_value' => 0, 'unique_customers' => 0, 'total_items_sold' => 0,
        'completed_orders' => 0, 'pending_orders' => 0, 'processing_orders' => 0,
        'shipped_orders' => 0, 'cancelled_orders' => 0,
    ];
}

/**
 * Order totals for a period ($start/$end null = all time). One row per order, so nothing is
 * counted twice. Keys: total_orders (every status), total_revenue and avg_order_value
 * (delivered orders), sales_booked and booked_orders (all but cancelled), unique_customers,
 * total_items_sold (items in delivered orders), <status>_orders counts.
 */
function report_summary(PDO $pdo, $start, $end)
{
    $params = [];
    $range = report_range_where($start, $end, $params);
    $revenue = report_revenue_sql();
    $booked = report_booked_sql();
    $status_counts = report_status_count_sql('o', '_orders');

    $row = report_row($pdo, "
        SELECT
            COUNT(*) AS total_orders,
            COALESCE(SUM(CASE WHEN $revenue THEN o.total_amount END), 0) AS total_revenue,
            COALESCE(AVG(CASE WHEN $revenue THEN o.total_amount END), 0) AS avg_order_value,
            COALESCE(SUM(CASE WHEN $booked THEN o.total_amount END), 0) AS sales_booked,
            COUNT(CASE WHEN $booked THEN 1 END) AS booked_orders,
            COUNT(DISTINCT o.user_id) AS unique_customers,
            COALESCE(SUM(CASE WHEN $revenue THEN items.units END), 0) AS total_items_sold,
            $status_counts
        FROM orders o
        LEFT JOIN (
            SELECT order_id, SUM(quantity) AS units FROM order_items GROUP BY order_id
        ) items ON items.order_id = o.id
        WHERE $range
    ", $params);
    return $row + report_empty_summary();
}

/**
 * Orders per day in the period, newest first. Keys: date, orders_count (every status),
 * daily_revenue (delivered), daily_booked (all but cancelled), <status>_count.
 */
function report_daily(PDO $pdo, $start, $end, $limit = null)
{
    $revenue = report_revenue_sql();
    $booked = report_booked_sql();
    $status_counts = report_status_count_sql('o', '_count');

    return report_rows($pdo, "
        SELECT
            DATE(o.created_at) AS date,
            COUNT(*) AS orders_count,
            COALESCE(SUM(CASE WHEN $revenue THEN o.total_amount END), 0) AS daily_revenue,
            COALESCE(SUM(CASE WHEN $booked THEN o.total_amount END), 0) AS daily_booked,
            $status_counts
        FROM orders o
        WHERE " . report_range_sql() . "
        GROUP BY DATE(o.created_at)
        ORDER BY date DESC" . report_limit_sql($limit), [$start, $end]);
}

/**
 * Best-selling products from delivered orders in the period.
 * $order_by 'sold' (units, default) or 'revenue'.
 * Keys: id, name, price, total_sold / quantity_sold, revenue, order_count / orders_count.
 */
function report_top_products(PDO $pdo, $start, $end, $limit = null, $order_by = 'sold')
{
    $order = $order_by === 'revenue' ? 'revenue DESC, total_sold DESC' : 'total_sold DESC, revenue DESC';

    return report_rows($pdo, "
        SELECT
            p.id,
            p.name,
            p.price,
            SUM(oi.quantity) AS total_sold,
            SUM(oi.quantity) AS quantity_sold,
            SUM(oi.quantity * oi.price) AS revenue,
            COUNT(DISTINCT oi.order_id) AS order_count,
            COUNT(DISTINCT oi.order_id) AS orders_count
        FROM order_items oi
        JOIN orders o ON o.id = oi.order_id
        JOIN products p ON p.id = oi.product_id
        WHERE " . report_revenue_sql() . " AND " . report_range_sql() . "
        GROUP BY p.id, p.name, p.price
        ORDER BY $order, p.name" . report_limit_sql($limit), [$start, $end]);
}

/**
 * Suppliers ranked by revenue from their items in delivered orders ($start/$end null = all time).
 * Lists every supplier with an active product or with sales in the period. Sales of products
 * that were deleted later still count; products_count counts active products only.
 * Keys: id, supplier_name, email, products_count, total_items_sold / items_sold,
 * total_revenue / revenue, orders_received (delivered orders containing their items).
 */
function report_top_suppliers(PDO $pdo, $start, $end, $limit = null)
{
    $params = [];
    $range = report_range_where($start, $end, $params);

    return report_rows($pdo, "
        SELECT
            u.id,
            u.username AS supplier_name,
            u.email,
            (SELECT COUNT(*) FROM products pc WHERE pc.supplier_id = u.id AND pc.is_deleted = 0) AS products_count,
            COALESCE(s.items_sold, 0) AS total_items_sold,
            COALESCE(s.items_sold, 0) AS items_sold,
            COALESCE(s.revenue, 0) AS total_revenue,
            COALESCE(s.revenue, 0) AS revenue,
            COALESCE(s.orders_received, 0) AS orders_received
        FROM users u
        LEFT JOIN (
            SELECT
                p.supplier_id,
                SUM(oi.quantity) AS items_sold,
                SUM(oi.quantity * oi.price) AS revenue,
                COUNT(DISTINCT o.id) AS orders_received
            FROM orders o
            JOIN order_items oi ON oi.order_id = o.id
            JOIN products p ON p.id = oi.product_id
            WHERE " . report_revenue_sql() . " AND $range
            GROUP BY p.supplier_id
        ) s ON s.supplier_id = u.id
        WHERE u.role = 'supplier'
          AND (s.supplier_id IS NOT NULL
               OR EXISTS (SELECT 1 FROM products pa WHERE pa.supplier_id = u.id AND pa.is_deleted = 0))
        ORDER BY total_revenue DESC, products_count DESC, supplier_name" . report_limit_sql($limit), $params);
}

/**
 * Buyers ranked by money spent on delivered orders in the period.
 * Keys: id, buyer_name, email, orders_count, total_spent, avg_order_value.
 */
function report_top_buyers(PDO $pdo, $start, $end, $limit = null)
{
    return report_rows($pdo, "
        SELECT
            u.id,
            u.username AS buyer_name,
            u.email,
            COUNT(*) AS orders_count,
            COALESCE(SUM(o.total_amount), 0) AS total_spent,
            COALESCE(AVG(o.total_amount), 0) AS avg_order_value
        FROM orders o
        JOIN users u ON u.id = o.user_id
        WHERE u.role = 'buyer' AND " . report_revenue_sql() . " AND " . report_range_sql() . "
        GROUP BY u.id, u.username, u.email
        ORDER BY total_spent DESC, buyer_name" . report_limit_sql($limit), [$start, $end]);
}

/**
 * Orders per status in the period ($start/$end null = all time), most orders first.
 * Only the 'completed' row is revenue; for other statuses the amount is just order value.
 * Keys: status, count, revenue / total_revenue (sum of order totals), avg_amount.
 */
function report_status_breakdown(PDO $pdo, $start, $end)
{
    $params = [];
    $range = report_range_where($start, $end, $params);

    return report_rows($pdo, "
        SELECT
            o.status,
            COUNT(*) AS count,
            COALESCE(SUM(o.total_amount), 0) AS revenue,
            COALESCE(SUM(o.total_amount), 0) AS total_revenue,
            COALESCE(AVG(o.total_amount), 0) AS avg_amount
        FROM orders o
        WHERE $range
        GROUP BY o.status
        ORDER BY count DESC, o.status", $params);
}

/**
 * Every order in the period, newest first.
 * Keys: id, customer_name, created_at, status, total_amount, items_count (order lines).
 */
function report_orders(PDO $pdo, $start, $end)
{
    return report_rows($pdo, "
        SELECT
            o.id,
            u.username AS customer_name,
            o.created_at,
            o.status,
            o.total_amount,
            (SELECT COUNT(*) FROM order_items oi WHERE oi.order_id = o.id) AS items_count
        FROM orders o
        JOIN users u ON u.id = o.user_id
        WHERE " . report_range_sql() . "
        ORDER BY o.created_at DESC, o.id DESC", [$start, $end]);
}

/* ------------------------------------------------------------------------------------------
 * Admin analytics (analytics.php, admin-export-analytics-csv.php, admin-export-analytics-pdf.php)
 * ---------------------------------------------------------------------------------------- */

/**
 * Revenue per month for the last $months calendar months (this month included), oldest first.
 * Keys: month (Y-m), orders (delivered orders), revenue.
 */
function report_monthly_revenue(PDO $pdo, $months = 12)
{
    [$start, $end] = report_calendar_months($pdo, $months);

    return report_rows($pdo, "
        SELECT
            DATE_FORMAT(o.created_at, '%Y-%m') AS month,
            COUNT(*) AS orders,
            COALESCE(SUM(o.total_amount), 0) AS revenue
        FROM orders o
        WHERE " . report_revenue_sql() . " AND " . report_range_sql() . "
        GROUP BY DATE_FORMAT(o.created_at, '%Y-%m')
        ORDER BY month ASC", [$start, $end]);
}

/**
 * Store-wide totals of all time: user and product counts plus every key of report_summary().
 */
function report_overall(PDO $pdo)
{
    $counts = report_row($pdo, "
        SELECT
            (SELECT COUNT(*) FROM users WHERE role = 'buyer') AS total_buyers,
            (SELECT COUNT(*) FROM users WHERE role = 'supplier') AS total_suppliers,
            (SELECT COUNT(*) FROM products WHERE is_deleted = 0) AS total_products
    ");
    return $counts + report_summary($pdo, null, null);
}

/**
 * New users, orders and products of the last $days days, newest first.
 * Keys: activity_type, description, activity_date, additional_info.
 */
function report_recent_activity(PDO $pdo, $days = 7, $limit = 20)
{
    $days = max(1, (int) $days);
    $rows = report_rows($pdo, "
        SELECT 'New User' AS activity_type, username AS description, created_at AS activity_date,
               role AS additional_info, NULL AS amount, id AS ref_id
        FROM users
        WHERE created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)

        UNION ALL

        SELECT 'New Order', NULL, created_at, status, total_amount, id
        FROM orders
        WHERE created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)

        UNION ALL

        SELECT 'New Product', name, created_at, NULL, price, id
        FROM products
        WHERE created_at >= DATE_SUB(NOW(), INTERVAL ? DAY) AND is_deleted = 0

        ORDER BY activity_date DESC" . report_limit_sql($limit), [$days, $days, $days]);

    // Amounts are rupees (₹); they used to be shown with a dollar sign
    foreach ($rows as &$row) {
        if ($row['activity_type'] === 'New Order') {
            $row['description'] = 'Order #' . $row['ref_id'] . ' - ₹' . number_format((float) $row['amount'], 2);
        } elseif ($row['activity_type'] === 'New Product') {
            $row['additional_info'] = '₹' . number_format((float) $row['amount'], 2);
        }
    }
    unset($row);
    return $rows;
}

/* ------------------------------------------------------------------------------------------
 * Seller analytics (supplier-analytics.php, supplier-export-analytics-csv.php,
 * supplier-export-analytics-pdf.php). Only the seller's own items are counted.
 * ---------------------------------------------------------------------------------------- */

/**
 * The seller's totals for the period. Order figures count orders that contain at least one of
 * the seller's items; money and units only count the seller's items.
 * Keys: total_products, in_stock_products, out_of_stock_products (current, not dated),
 * total_orders, <status>_orders, total_items_sold, total_revenue, sales_booked,
 * avg_order_value (seller's share per delivered order).
 */
function report_seller_summary(PDO $pdo, $seller_id, $start, $end)
{
    $seller_id = (int) $seller_id;

    $products = report_row($pdo, "
        SELECT
            COUNT(*) AS total_products,
            COUNT(CASE WHEN stock_quantity > 0 THEN 1 END) AS in_stock_products,
            COUNT(CASE WHEN stock_quantity = 0 THEN 1 END) AS out_of_stock_products
        FROM products
        WHERE supplier_id = ? AND is_deleted = 0
    ", [$seller_id]);

    $revenue = report_revenue_sql('so');
    $booked = report_booked_sql('so');
    $status_counts = report_status_count_sql('so', '_orders');

    // so = one row per order: the seller's units and money in that order
    $orders = report_row($pdo, "
        SELECT
            COUNT(*) AS total_orders,
            $status_counts,
            COALESCE(SUM(CASE WHEN $revenue THEN so.units END), 0) AS total_items_sold,
            COALESCE(SUM(CASE WHEN $revenue THEN so.amount END), 0) AS total_revenue,
            COALESCE(AVG(CASE WHEN $revenue THEN so.amount END), 0) AS avg_order_value,
            COALESCE(SUM(CASE WHEN $booked THEN so.amount END), 0) AS sales_booked
        FROM (
            SELECT o.id, o.status, SUM(oi.quantity) AS units, SUM(oi.quantity * oi.price) AS amount
            FROM orders o
            JOIN order_items oi ON oi.order_id = o.id
            JOIN products p ON p.id = oi.product_id
            WHERE p.supplier_id = ? AND " . report_range_sql() . "
            GROUP BY o.id, o.status
        ) so
    ", [$seller_id, $start, $end]);

    return $products + $orders;
}

/**
 * Every active product of the seller with its sales in the period, best revenue first.
 * Keys: id, name, price, stock_quantity, created_at, total_sold, total_revenue,
 * order_count (delivered orders), total_orders (orders of any status).
 */
function report_seller_products(PDO $pdo, $seller_id, $start, $end, $limit = null)
{
    $seller_id = (int) $seller_id;
    $revenue = report_revenue_sql();

    return report_rows($pdo, "
        SELECT
            p.id,
            p.name,
            p.price,
            p.stock_quantity,
            p.created_at,
            COALESCE(s.units, 0) AS total_sold,
            COALESCE(s.amount, 0) AS total_revenue,
            COALESCE(s.delivered_orders, 0) AS order_count,
            COALESCE(s.all_orders, 0) AS total_orders
        FROM products p
        LEFT JOIN (
            SELECT
                oi.product_id,
                SUM(CASE WHEN $revenue THEN oi.quantity ELSE 0 END) AS units,
                SUM(CASE WHEN $revenue THEN oi.quantity * oi.price ELSE 0 END) AS amount,
                COUNT(DISTINCT CASE WHEN $revenue THEN o.id END) AS delivered_orders,
                COUNT(DISTINCT o.id) AS all_orders
            FROM orders o
            JOIN order_items oi ON oi.order_id = o.id
            JOIN products sp ON sp.id = oi.product_id
            WHERE sp.supplier_id = ? AND " . report_range_sql() . "
            GROUP BY oi.product_id
        ) s ON s.product_id = p.id
        WHERE p.supplier_id = ? AND p.is_deleted = 0
        ORDER BY total_revenue DESC, total_sold DESC, p.name" . report_limit_sql($limit),
        [$seller_id, $start, $end, $seller_id]);
}

/**
 * The seller's products that were ordered in the period, most units delivered first.
 * Keys: id, name, price, quantity_sold, revenue, order_count (delivered orders),
 * total_orders (orders of any status).
 */
function report_seller_top_products(PDO $pdo, $seller_id, $start, $end, $limit = 10)
{
    $revenue = report_revenue_sql();

    return report_rows($pdo, "
        SELECT
            p.id,
            p.name,
            p.price,
            COALESCE(SUM(CASE WHEN $revenue THEN oi.quantity END), 0) AS quantity_sold,
            COALESCE(SUM(CASE WHEN $revenue THEN oi.quantity * oi.price END), 0) AS revenue,
            COUNT(DISTINCT CASE WHEN $revenue THEN o.id END) AS order_count,
            COUNT(DISTINCT o.id) AS total_orders
        FROM orders o
        JOIN order_items oi ON oi.order_id = o.id
        JOIN products p ON p.id = oi.product_id
        WHERE p.supplier_id = ? AND " . report_range_sql() . "
        GROUP BY p.id, p.name, p.price
        ORDER BY quantity_sold DESC, revenue DESC, p.name" . report_limit_sql($limit),
        [(int) $seller_id, $start, $end]);
}

/**
 * The seller's sales per month for the last $months calendar months (this month included),
 * oldest first. Keys: month (Y-m), orders (any status), completed_orders, items_sold, revenue.
 */
function report_seller_monthly(PDO $pdo, $seller_id, $months = 12)
{
    [$start, $end] = report_calendar_months($pdo, $months);
    $revenue = report_revenue_sql();

    return report_rows($pdo, "
        SELECT
            DATE_FORMAT(o.created_at, '%Y-%m') AS month,
            COUNT(DISTINCT o.id) AS orders,
            COUNT(DISTINCT CASE WHEN $revenue THEN o.id END) AS completed_orders,
            COALESCE(SUM(CASE WHEN $revenue THEN oi.quantity END), 0) AS items_sold,
            COALESCE(SUM(CASE WHEN $revenue THEN oi.quantity * oi.price END), 0) AS revenue
        FROM orders o
        JOIN order_items oi ON oi.order_id = o.id
        JOIN products p ON p.id = oi.product_id
        WHERE p.supplier_id = ? AND " . report_range_sql() . "
        GROUP BY DATE_FORMAT(o.created_at, '%Y-%m')
        ORDER BY month ASC", [(int) $seller_id, $start, $end]);
}

/**
 * The seller's latest orders. total_amount is the seller's share (their items only);
 * order_total is the whole order, which can include other sellers' items.
 * Keys: id, created_at, status, total_amount, order_total, buyer_name, item_count.
 */
function report_seller_recent_orders(PDO $pdo, $seller_id, $limit = 10)
{
    return report_rows($pdo, "
        SELECT
            o.id,
            o.created_at,
            o.status,
            SUM(oi.quantity * oi.price) AS total_amount,
            o.total_amount AS order_total,
            u.username AS buyer_name,
            COUNT(oi.id) AS item_count
        FROM orders o
        JOIN order_items oi ON oi.order_id = o.id
        JOIN products p ON p.id = oi.product_id
        JOIN users u ON u.id = o.user_id
        WHERE p.supplier_id = ?
        GROUP BY o.id, o.created_at, o.status, o.total_amount, u.username
        ORDER BY o.created_at DESC, o.id DESC" . report_limit_sql($limit), [(int) $seller_id]);
}
