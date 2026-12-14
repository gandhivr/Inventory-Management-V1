<?php
// Start session for authentication
session_start();

// Include database connection
require_once 'config/database.php';
// Shared report queries (same numbers as analytics.php)
require_once 'includes/report-data.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    // Redirect non-admins to login page
    header('Location: login.php');
    exit(); // Stop execution
}

try {
    // Revenue = delivered (completed) orders, per month for the last 12 calendar months
    $monthly_revenue = report_monthly_revenue($pdo, 12);

    // Top products by revenue from delivered orders in the last 3 months
    [$three_months_start, $today] = report_last_months($pdo, 3);
    $top_products = report_top_products($pdo, $three_months_start, $today, 20, 'revenue');

    // Supplier revenue of all time (each supplier's own items in delivered orders)
    $supplier_performance = report_top_suppliers($pdo, null, null);

    // Orders per status in the last 3 months (only the completed row is revenue)
    $order_analytics = report_status_breakdown($pdo, $three_months_start, $today);

    // Store-wide totals of all time
    $overall_stats = report_overall($pdo);

    // Set headers for CSV download
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=admin_analytics_' . date('Y-m-d') . '.csv');
    
    // Create output stream
    $output = fopen('php://output', 'w');
    
    // Add BOM for Excel UTF-8 support
    fprintf($output, chr(0xEF).chr(0xBB).chr(0xBF));
    
    // Add report header
    fputcsv($output, ['Admin Analytics Report']);
    fputcsv($output, ['Generated', date('Y-m-d H:i:s')]);
    fputcsv($output, []);
    
    // Overall Statistics
    fputcsv($output, ['OVERALL STATISTICS']);
    fputcsv($output, ['Metric', 'Value']);
    fputcsv($output, ['Total Buyers', $overall_stats['total_buyers']]);
    fputcsv($output, ['Total Suppliers', $overall_stats['total_suppliers']]);
    fputcsv($output, ['Total Products', $overall_stats['total_products']]);
    fputcsv($output, ['Total Orders', $overall_stats['total_orders']]);
    fputcsv($output, ['Delivered Orders', $overall_stats['completed_orders']]);
    fputcsv($output, ['Total Revenue (₹, delivered orders)', number_format($overall_stats['total_revenue'], 2)]);
    fputcsv($output, ['Sales Booked (₹, all except cancelled)', number_format($overall_stats['sales_booked'], 2)]);
    fputcsv($output, []);

    // Order Analytics by Status
    fputcsv($output, ['ORDER ANALYTICS BY STATUS (Last 3 Months)']);
    // Order value per status; only the Completed row is revenue
    fputcsv($output, ['Status', 'Count', 'Average Amount (₹)', 'Total Value (₹)']);
    foreach ($order_analytics as $order) {
        fputcsv($output, [
            // ?? '' because the status column can be NULL
            ucfirst($order['status'] ?? ''),
            $order['count'],
            number_format($order['avg_amount'], 2),
            number_format($order['total_revenue'], 2)
        ]);
    }
    fputcsv($output, []);
    
    // Monthly Revenue Trend
    fputcsv($output, ['MONTHLY REVENUE TREND (Last 12 Months, delivered orders)']);
    fputcsv($output, ['Month', 'Orders', 'Revenue (₹)']);
    foreach ($monthly_revenue as $month) {
        fputcsv($output, [
            $month['month'],
            $month['orders'],
            number_format($month['revenue'], 2)
        ]);
    }
    fputcsv($output, []);
    
    // Top Products
    fputcsv($output, ['TOP PRODUCTS BY REVENUE (Last 3 Months)']);
    fputcsv($output, ['Rank', 'Product Name', 'Revenue (₹)', 'Quantity Sold', 'Orders']);
    foreach ($top_products as $index => $product) {
        fputcsv($output, [
            $index + 1,
            $product['name'],
            number_format($product['revenue'], 2),
            $product['quantity_sold'],
            $product['orders_count']
        ]);
    }
    fputcsv($output, []);
    
    // Supplier Performance
    fputcsv($output, ['SUPPLIER PERFORMANCE (All Time, delivered orders)']);
    fputcsv($output, ['Supplier Name', 'Products', 'Items Sold', 'Revenue (₹)', 'Orders Received']);
    foreach ($supplier_performance as $supplier) {
        fputcsv($output, [
            $supplier['supplier_name'],
            $supplier['products_count'],
            $supplier['items_sold'],
            number_format($supplier['revenue'], 2),
            $supplier['orders_received']
        ]);
    }
    
    fclose($output);
    exit();

} catch (PDOException $e) {
    die('Error: ' . htmlspecialchars($e->getMessage()));
}
?>
