<?php
session_start();
require_once 'config/database.php';
// Shared report queries (same numbers as supplier-analytics.php)
require_once 'includes/report-data.php';

// Check if user is logged in and is a supplier
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'supplier') {
    header('Location: login.php');
    exit();
}

$supplier_id = (int) $_SESSION['user_id'];
$supplier_name = $_SESSION['username'];

// Report period (default: last 90 days up to today, both days included; only real Y-m-d dates)
[$start_date, $end_date] = report_dates($pdo, 90);

// Only this seller's own items are counted. Revenue = delivered (completed) orders.
try {
    // Every active product with its sales in the period
    $products = report_seller_products($pdo, $supplier_id, $start_date, $end_date);

    // Monthly sales trend, last 12 calendar months
    $monthly_data = report_seller_monthly($pdo, $supplier_id, 12);

    // Summary for the period
    $summary = report_seller_summary($pdo, $supplier_id, $start_date, $end_date);

    // Set headers for CSV download
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=analytics_report_' . date('Y-m-d') . '.csv');
    
    // Create output stream
    $output = fopen('php://output', 'w');
    
    // Add BOM for Excel UTF-8 support
    fprintf($output, chr(0xEF).chr(0xBB).chr(0xBF));
    
    // Add report header
    fputcsv($output, ['Supplier Analytics Report']);
    fputcsv($output, ['Supplier', $supplier_name]);
    fputcsv($output, ['Date Range', $start_date . ' to ' . $end_date]);
    fputcsv($output, ['Generated', date('Y-m-d H:i:s')]);
    fputcsv($output, []);
    
    // Summary Statistics Section
    fputcsv($output, ['SUMMARY STATISTICS']);
    fputcsv($output, ['Metric', 'Value']);
    fputcsv($output, ['Total Products', $summary['total_products']]);
    fputcsv($output, ['In Stock Products', $summary['in_stock_products']]);
    fputcsv($output, ['Out of Stock Products', $summary['out_of_stock_products']]);
    fputcsv($output, ['Total Orders', $summary['total_orders']]);
    fputcsv($output, ['Completed Orders', $summary['completed_orders']]);
    fputcsv($output, ['Total Items Sold (delivered orders)', $summary['total_items_sold']]);
    fputcsv($output, ['Total Revenue (₹, delivered orders)', number_format($summary['total_revenue'], 2)]);
    fputcsv($output, ['Average Order Value (₹, delivered orders)', number_format($summary['avg_order_value'], 2)]);
    fputcsv($output, []);
    
    // Product Performance Section
    fputcsv($output, ['PRODUCT PERFORMANCE']);
    fputcsv($output, ['Product ID', 'Product Name', 'Price (₹)', 'Current Stock', 'Units Sold', 'Revenue (₹)', 'Orders', 'Created Date']);
    foreach ($products as $product) {
        fputcsv($output, [
            $product['id'],
            $product['name'],
            number_format($product['price'], 2),
            $product['stock_quantity'],
            $product['total_sold'],
            number_format($product['total_revenue'], 2),
            $product['order_count'],
            date('Y-m-d', strtotime($product['created_at']))
        ]);
    }
    fputcsv($output, []);
    
    // Monthly Sales Trend Section
    fputcsv($output, ['MONTHLY SALES TREND']);
    fputcsv($output, ['Month', 'Total Orders', 'Completed Orders', 'Items Sold', 'Revenue (₹)']);
    foreach ($monthly_data as $month) {
        fputcsv($output, [
            $month['month'],
            $month['orders'],
            $month['completed_orders'],
            $month['items_sold'],
            number_format($month['revenue'], 2)
        ]);
    }
    
    fclose($output);
    exit();

} catch (PDOException $e) {
    die('Error: ' . htmlspecialchars($e->getMessage()));
}
?>
