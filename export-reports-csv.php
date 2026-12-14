<?php
// Start session to access $_SESSION superglobal
session_start();
// Include file to access $pdo database object
require_once 'config/database.php';
// Shared report queries (same numbers as reports.php)
require_once 'includes/report-data.php';

// Check session variables with isset() and logical operators
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    // Send HTTP redirect header
    header('Location: login.php');
    // Stop script execution
    exit();
}

// Report period (default: last 30 days up to today, both days included; only real Y-m-d dates)
[$start_date, $end_date] = report_dates($pdo, 30);
// Only known report types (the type is also used in the file name); anything else is the summary
$report_type = $_GET['type'] ?? 'summary';
if (!in_array($report_type, ['sales', 'products', 'suppliers', 'buyers', 'orders', 'summary'], true)) {
    $report_type = 'summary';
}

// HTTP headers for CSV file download
header('Content-Type: text/csv');
// String concatenation with . operator for dynamic filename
header('Content-Disposition: attachment; filename="' . $report_type . '_report_' . date('Y-m-d') . '.csv"');

// fopen() function creates file handle for output stream
$output = fopen('php://output', 'w');

// Try-catch block for exception handling
try {
    // Switch statement for different report types
    switch ($report_type) {
        case 'sales':
            // fputcsv() function writes array as CSV row
            fputcsv($output, ['Sales Report - ' . $start_date . ' to ' . $end_date]);
            // Same daily figures as reports.php: all orders per day, revenue from delivered orders
            fputcsv($output, ['Date', 'Orders Count', 'Delivered Orders', 'Daily Revenue (delivered orders)']);

            foreach (report_daily($pdo, $start_date, $end_date) as $row) {
                fputcsv($output, [
                    $row['date'],
                    $row['orders_count'],
                    $row['completed_count'],
                    // String concatenation with number_format() function
                    '₹' . number_format($row['daily_revenue'], 2)
                ]);
            }
            break;

        case 'products':
            fputcsv($output, ['Top Products Report - ' . $start_date . ' to ' . $end_date]);
            fputcsv($output, ['Product Name', 'Unit Price', 'Total Sold', 'Revenue', 'Order Count']);

            // Items of delivered orders only
            foreach (report_top_products($pdo, $start_date, $end_date) as $row) {
                // Array with formatted currency values
                fputcsv($output, [
                    $row['name'],
                    '₹' . number_format($row['price'], 2),
                    $row['total_sold'],
                    '₹' . number_format($row['revenue'], 2),
                    $row['order_count']
                ]);
            }
            break;

        case 'suppliers':
            // Top Suppliers CSV
            fputcsv($output, ['Top Suppliers Report - ' . $start_date . ' to ' . $end_date]);
            fputcsv($output, ['Supplier Name', 'Email', 'Products Count', 'Items Sold', 'Total Revenue']);

            // Each supplier's own items in delivered orders of the period
            foreach (report_top_suppliers($pdo, $start_date, $end_date) as $row) {
                fputcsv($output, [
                    $row['supplier_name'],
                    $row['email'],
                    $row['products_count'],
                    $row['total_items_sold'],
                    '₹' . number_format($row['total_revenue'], 2)
                ]);
            }
            break;

        case 'buyers':
            // Top Buyers CSV
            fputcsv($output, ['Top Buyers Report - ' . $start_date . ' to ' . $end_date]);
            fputcsv($output, ['Buyer Name', 'Email', 'Orders Count', 'Total Spent', 'Average Order Value']);

            // Delivered orders only
            foreach (report_top_buyers($pdo, $start_date, $end_date) as $row) {
                fputcsv($output, [
                    $row['buyer_name'],
                    $row['email'],
                    $row['orders_count'],
                    '₹' . number_format($row['total_spent'], 2),
                    '₹' . number_format($row['avg_order_value'], 2)
                ]);
            }
            break;

        case 'orders':
            fputcsv($output, ['Orders Report - ' . $start_date . ' to ' . $end_date]);
            fputcsv($output, ['Order ID', 'Customer', 'Date', 'Status', 'Total Amount', 'Items Count']);

            foreach (report_orders($pdo, $start_date, $end_date) as $row) {
                fputcsv($output, [
                    // String concatenation with # prefix
                    '#' . $row['id'],
                    $row['customer_name'],
                    // date() and strtotime() functions for formatting
                    date('Y-m-d H:i', strtotime($row['created_at'])),
                    // ucfirst() capitalizes first letter (?? '' because the status column can be NULL)
                    ucfirst($row['status'] ?? ''),
                    '₹' . number_format($row['total_amount'], 2),
                    $row['items_count']
                ]);
            }
            break;

        default:
            // Default case in switch statement
            fputcsv($output, ['Summary Report - ' . $start_date . ' to ' . $end_date]);
            // Empty array creates blank CSV row
            fputcsv($output, []);
            
            // Same summary as reports.php (one row per order, so nothing is counted twice)
            $summary = report_summary($pdo, $start_date, $end_date);

            // Multiple fputcsv() calls with array access
            fputcsv($output, ['Metric', 'Value']);
            fputcsv($output, ['Total Orders', $summary['total_orders']]);
            fputcsv($output, ['Delivered Orders', $summary['completed_orders']]);
            fputcsv($output, ['Total Revenue (delivered orders)', '₹' . number_format($summary['total_revenue'], 2)]);
            fputcsv($output, ['Sales Booked (all except cancelled)', '₹' . number_format($summary['sales_booked'], 2)]);
            fputcsv($output, ['Average Order Value (delivered orders)', '₹' . number_format($summary['avg_order_value'], 2)]);
            fputcsv($output, ['Unique Customers', $summary['unique_customers']]);
            fputcsv($output, ['Total Items Sold (delivered orders)', $summary['total_items_sold']]);

            fputcsv($output, []);
            fputcsv($output, ['Order Status Distribution']);
            // Order value per status; only the Completed row is revenue
            fputcsv($output, ['Status', 'Count', 'Order Value']);

            foreach (report_status_breakdown($pdo, $start_date, $end_date) as $row) {
                fputcsv($output, [
                    // ?? '' because the status column can be NULL
                    ucfirst($row['status'] ?? ''),
                    $row['count'],
                    '₹' . number_format($row['revenue'], 2)
                ]);
            }
            break;
    }

// Catch PDOException class for database errors
} catch (PDOException $e) {
    // getMessage() method gets exception error message
    fputcsv($output, ['Error generating report: ' . $e->getMessage()]);
}

// fclose() function closes file handle
fclose($output);
// exit() stops script execution
exit();
?>