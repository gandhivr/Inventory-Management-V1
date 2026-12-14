<?php
// Start session to access user authentication data
session_start();
// Include database connection configuration
require_once 'config/database.php';
// Shared report queries (same numbers as reports.php)
require_once 'includes/report-data.php';

// Authentication check using session variables and conditional logic
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    // HTTP header redirect for unauthorized access
    header('Location: login.php');
    exit();
}

// Report period (default: last 30 days up to today, both days included; only real Y-m-d dates)
[$start_date, $end_date] = report_dates($pdo, 30);
// Only known report types (the type is also used in the file name); anything else is the summary
$report_type = $_GET['type'] ?? 'summary';
if (!in_array($report_type, ['sales', 'products', 'suppliers', 'buyers', 'orders', 'summary'], true)) {
    $report_type = 'summary';
}
// Escaped period for the HTML headings
$period_html = htmlspecialchars($start_date . ' to ' . $end_date, ENT_QUOTES, 'UTF-8');

// HTTP headers for Excel file download and browser cache control
header('Content-Type: application/vnd.ms-excel');
header('Content-Disposition: attachment; filename="' . $report_type . '_report_' . date('Y-m-d') . '.xls"');
header('Pragma: no-cache');
header('Expires: 0');

// HTML output with Excel-specific XML namespaces for proper formatting
echo '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel" xmlns="http://www.w3.org/TR/REC-html40">';
echo '<head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head>';
echo '<body>';

// Exception handling with try-catch block
try {
    // Switch statement for different report types
    switch ($report_type) {
        case 'sales':
            // String concatenation for dynamic HTML content
            echo '<h2>Sales Report - ' . $period_html . '</h2>';
            echo '<table border="1">';
            echo '<tr style="background-color: #4CAF50; color: white; font-weight: bold;">';
            // Same daily figures as reports.php: all orders per day, revenue from delivered orders
            echo '<th>Date</th><th>Orders Count</th><th>Delivered Orders</th><th>Daily Revenue (delivered orders)</th>';
            echo '</tr>';

            foreach (report_daily($pdo, $start_date, $end_date) as $row) {
                echo '<tr>';
                echo '<td>' . $row['date'] . '</td>';
                echo '<td>' . $row['orders_count'] . '</td>';
                echo '<td>' . $row['completed_count'] . '</td>';
                echo '<td>₹' . number_format($row['daily_revenue'], 2) . '</td>';
                echo '</tr>';
            }
            echo '</table>';
            break;

        case 'products':
            // HTML table generation for product analytics
            echo '<h2>Top Products Report - ' . $period_html . '</h2>';
            echo '<table border="1">';
            echo '<tr style="background-color: #2196F3; color: white; font-weight: bold;">';
            echo '<th>Product Name</th><th>Unit Price</th><th>Total Sold</th><th>Revenue</th><th>Order Count</th>';
            echo '</tr>';

            // Items of delivered orders only
            foreach (report_top_products($pdo, $start_date, $end_date) as $row) {
                echo '<tr>';
                // XSS prevention using htmlspecialchars function
                echo '<td>' . htmlspecialchars($row['name']) . '</td>';
                echo '<td>₹' . number_format($row['price'], 2) . '</td>';
                echo '<td>' . $row['total_sold'] . '</td>';
                echo '<td>₹' . number_format($row['revenue'], 2) . '</td>';
                echo '<td>' . $row['order_count'] . '</td>';
                echo '</tr>';
            }
            echo '</table>';
            break;

        case 'suppliers':
            // Supplier performance report generation
            echo '<h2>Top Suppliers Report - ' . $period_html . '</h2>';
            echo '<table border="1">';
            echo '<tr style="background-color: #FF9800; color: white; font-weight: bold;">';
            echo '<th>Supplier Name</th><th>Email</th><th>Products Count</th><th>Items Sold</th><th>Total Revenue</th>';
            echo '</tr>';

            // Each supplier's own items in delivered orders of the period
            foreach (report_top_suppliers($pdo, $start_date, $end_date) as $row) {
                echo '<tr>';
                echo '<td>' . htmlspecialchars($row['supplier_name']) . '</td>';
                // ?? '' because the email column can be NULL (PHP 8.1+ "Deprecated" warning)
                echo '<td>' . htmlspecialchars($row['email'] ?? '') . '</td>';
                echo '<td>' . $row['products_count'] . '</td>';
                echo '<td>' . $row['total_items_sold'] . '</td>';
                echo '<td>₹' . number_format($row['total_revenue'], 2) . '</td>';
                echo '</tr>';
            }
            echo '</table>';
            break;

        case 'buyers':
            // Customer analytics with spending patterns
            echo '<h2>Top Buyers Report - ' . $period_html . '</h2>';
            echo '<table border="1">';
            echo '<tr style="background-color: #9C27B0; color: white; font-weight: bold;">';
            echo '<th>Buyer Name</th><th>Email</th><th>Orders Count</th><th>Total Spent</th><th>Average Order Value</th>';
            echo '</tr>';

            // Delivered orders only
            foreach (report_top_buyers($pdo, $start_date, $end_date) as $row) {
                echo '<tr>';
                echo '<td>' . htmlspecialchars($row['buyer_name']) . '</td>';
                // ?? '' because the email column can be NULL (PHP 8.1+ "Deprecated" warning)
                echo '<td>' . htmlspecialchars($row['email'] ?? '') . '</td>';
                echo '<td>' . $row['orders_count'] . '</td>';
                echo '<td>₹' . number_format($row['total_spent'], 2) . '</td>';
                echo '<td>₹' . number_format($row['avg_order_value'], 2) . '</td>';
                echo '</tr>';
            }
            echo '</table>';
            break;

        case 'orders':
            // Comprehensive order listing with customer details
            echo '<h2>Orders Report - ' . $period_html . '</h2>';
            echo '<table border="1">';
            echo '<tr style="background-color: #607D8B; color: white; font-weight: bold;">';
            echo '<th>Order ID</th><th>Customer</th><th>Date</th><th>Status</th><th>Total Amount</th><th>Items Count</th>';
            echo '</tr>';

            foreach (report_orders($pdo, $start_date, $end_date) as $row) {
                echo '<tr>';
                echo '<td>#' . $row['id'] . '</td>';
                echo '<td>' . htmlspecialchars($row['customer_name']) . '</td>';
                echo '<td>' . date('Y-m-d H:i', strtotime($row['created_at'])) . '</td>';
                // ?? '' because the status column can be NULL
                echo '<td>' . ucfirst($row['status'] ?? '') . '</td>';
                echo '<td>₹' . number_format($row['total_amount'], 2) . '</td>';
                echo '<td>' . $row['items_count'] . '</td>';
                echo '</tr>';
            }
            echo '</table>';
            break;

        default:
            // Default case for comprehensive business summary
            echo '<h2>Summary Report - ' . $period_html . '</h2>';

            // Same summary as reports.php (one row per order, so nothing is counted twice)
            $summary = report_summary($pdo, $start_date, $end_date);

            echo '<h3>Summary Statistics</h3>';
            echo '<table border="1">';
            echo '<tr style="background-color: #4CAF50; color: white; font-weight: bold;">';
            echo '<th>Metric</th><th>Value</th>';
            echo '</tr>';
            echo '<tr><td>Total Orders</td><td>' . number_format($summary['total_orders']) . '</td></tr>';
            echo '<tr><td>Delivered Orders</td><td>' . number_format($summary['completed_orders']) . '</td></tr>';
            echo '<tr><td>Total Revenue (delivered orders)</td><td>₹' . number_format($summary['total_revenue'], 2) . '</td></tr>';
            echo '<tr><td>Sales Booked (all except cancelled)</td><td>₹' . number_format($summary['sales_booked'], 2) . '</td></tr>';
            echo '<tr><td>Average Order Value (delivered orders)</td><td>₹' . number_format($summary['avg_order_value'], 2) . '</td></tr>';
            echo '<tr><td>Unique Customers</td><td>' . number_format($summary['unique_customers']) . '</td></tr>';
            echo '<tr><td>Total Items Sold (delivered orders)</td><td>' . number_format($summary['total_items_sold']) . '</td></tr>';
            echo '</table>';

            echo '<br><h3>Order Status Distribution</h3>';
            echo '<table border="1">';
            echo '<tr style="background-color: #2196F3; color: white; font-weight: bold;">';
            // Order value per status; only the Completed row is revenue
            echo '<th>Status</th><th>Count</th><th>Order Value</th>';
            echo '</tr>';

            foreach (report_status_breakdown($pdo, $start_date, $end_date) as $row) {
                echo '<tr>';
                // ?? '' because the status column can be NULL
                echo '<td>' . htmlspecialchars(ucfirst($row['status'] ?? '')) . '</td>';
                echo '<td>' . $row['count'] . '</td>';
                echo '<td>₹' . number_format($row['revenue'], 2) . '</td>';
                echo '</tr>';
            }
            echo '</table>';
            break;
    }

} catch (PDOException $e) {
    echo '<h2 style="color: red;">Error generating report</h2>';
    echo '<p>' . htmlspecialchars($e->getMessage()) . '</p>';
}

echo '<br><br>';
echo '<p style="font-size: 12px; color: #666;">Generated on: ' . date('Y-m-d H:i:s') . '</p>';
echo '<p style="font-size: 12px; color: #666;">Inventory Management System - Admin Reports</p>';
echo '</body></html>';

exit();
?>