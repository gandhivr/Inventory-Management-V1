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
    // Top 20 active products by revenue in the period
    $products = report_seller_products($pdo, $supplier_id, $start_date, $end_date, 20);

    // Monthly sales trend, last 12 calendar months, newest month first
    $monthly_data = array_reverse(report_seller_monthly($pdo, $supplier_id, 12));

    // Summary for the period
    $summary = report_seller_summary($pdo, $supplier_id, $start_date, $end_date);

} catch (PDOException $e) {
    die('Error: ' . htmlspecialchars($e->getMessage()));
}

// Generate HTML for PDF
ob_start();
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <style>
        body {
            font-family: Arial, sans-serif;
            margin: 20px;
            color: #333;
        }
        .header {
            text-align: center;
            margin-bottom: 30px;
            border-bottom: 3px solid #667eea;
            padding-bottom: 20px;
        }
        .header h1 {
            color: #667eea;
            margin: 0;
        }
        .header p {
            margin: 5px 0;
            color: #666;
        }
        .summary {
            background: #f0f4ff;
            padding: 20px;
            border-radius: 8px;
            margin-bottom: 30px;
            border-left: 4px solid #667eea;
        }
        .summary-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 20px;
            margin-top: 15px;
        }
        .summary-item {
            text-align: center;
            padding: 15px;
            background: white;
            border-radius: 6px;
        }
        .summary-item h3 {
            margin: 0;
            color: #667eea;
            font-size: 28px;
        }
        .summary-item p {
            margin: 5px 0 0 0;
            color: #666;
            font-size: 13px;
        }
        .section-title {
            color: #667eea;
            border-bottom: 2px solid #667eea;
            padding-bottom: 10px;
            margin: 30px 0 15px 0;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 15px;
        }
        th {
            background: #667eea;
            color: white;
            padding: 10px;
            text-align: left;
            font-weight: bold;
            font-size: 12px;
        }
        td {
            padding: 8px 10px;
            border-bottom: 1px solid #e5e7eb;
            font-size: 11px;
        }
        tr:nth-child(even) {
            background: #f9fafb;
        }
        .highlight {
            background: #fef3c7 !important;
        }
        .footer {
            margin-top: 40px;
            text-align: center;
            color: #666;
            font-size: 11px;
            border-top: 1px solid #e5e7eb;
            padding-top: 15px;
        }
        .page-break {
            page-break-after: always;
        }
    </style>
</head>
<body>
    <div class="header">
        <h1>📊 Analytics Report</h1>
        <p><strong>Supplier:</strong> <?php echo htmlspecialchars($supplier_name); ?></p>
        <p><strong>Period:</strong> <?php echo date('M j, Y', strtotime($start_date)); ?> - <?php echo date('M j, Y', strtotime($end_date)); ?></p>
        <p><strong>Generated:</strong> <?php echo date('F j, Y g:i A'); ?></p>
    </div>

    <div class="summary">
        <h3 style="margin: 0 0 15px 0; color: #667eea;">📈 Performance Summary</h3>
        <div class="summary-grid">
            <div class="summary-item">
                <h3><?php echo number_format($summary['total_products']); ?></h3>
                <p>Total Products</p>
            </div>
            <div class="summary-item">
                <h3>₹<?php echo number_format($summary['total_revenue'], 2); ?></h3>
                <p>Total Revenue (delivered orders)</p>
            </div>
            <div class="summary-item">
                <h3><?php echo number_format($summary['total_orders']); ?></h3>
                <p>Total Orders</p>
            </div>
            <div class="summary-item">
                <h3><?php echo number_format($summary['total_items_sold']); ?></h3>
                <p>Items Sold</p>
            </div>
            <div class="summary-item">
                <h3><?php echo number_format($summary['in_stock_products']); ?></h3>
                <p>In Stock</p>
            </div>
            <div class="summary-item">
                <h3><?php echo number_format($summary['out_of_stock_products']); ?></h3>
                <p>Out of Stock</p>
            </div>
            <div class="summary-item">
                <h3><?php echo number_format($summary['completed_orders']); ?></h3>
                <p>Completed Orders</p>
            </div>
            <div class="summary-item">
                <h3>₹<?php echo number_format($summary['avg_order_value'], 2); ?></h3>
                <p>Avg Order Value (delivered)</p>
            </div>
        </div>
    </div>

    <h2 class="section-title">🏆 Top Product Performance</h2>
    <?php if (empty($products)): ?>
        <p style="text-align: center; color: #666; padding: 20px;">No product data available for selected period.</p>
    <?php else: ?>
        <table>
            <thead>
                <tr>
                    <th>Rank</th>
                    <th>Product Name</th>
                    <th>Price</th>
                    <th>Stock</th>
                    <th>Units Sold</th>
                    <th>Revenue</th>
                    <th>Orders</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($products as $index => $product): ?>
                    <tr <?php echo $index < 3 ? 'class="highlight"' : ''; ?>>
                        <td><strong><?php echo $index + 1; ?></strong></td>
                        <td><?php echo htmlspecialchars($product['name']); ?></td>
                        <td>₹<?php echo number_format($product['price'], 2); ?></td>
                        <td><?php echo $product['stock_quantity']; ?></td>
                        <td><strong><?php echo number_format($product['total_sold']); ?></strong></td>
                        <td><strong>₹<?php echo number_format($product['total_revenue'], 2); ?></strong></td>
                        <td><?php echo $product['order_count']; ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>

    <div class="page-break"></div>

    <h2 class="section-title">📅 Monthly Sales Trend</h2>
    <?php if (empty($monthly_data)): ?>
        <p style="text-align: center; color: #666; padding: 20px;">No monthly sales data available.</p>
    <?php else: ?>
        <table>
            <thead>
                <tr>
                    <th>Month</th>
                    <th>Total Orders</th>
                    <th>Completed Orders</th>
                    <th>Items Sold</th>
                    <th>Revenue</th>
                </tr>
            </thead>
            <tbody>
                <?php 
                $total_monthly_revenue = 0;
                $total_monthly_orders = 0;
                foreach ($monthly_data as $month): 
                    $total_monthly_revenue += $month['revenue'];
                    $total_monthly_orders += $month['orders'];
                ?>
                    <tr>
                        <td><strong><?php echo date('F Y', strtotime($month['month'] . '-01')); ?></strong></td>
                        <td><?php echo number_format($month['orders']); ?></td>
                        <td><?php echo number_format($month['completed_orders']); ?></td>
                        <td><?php echo number_format($month['items_sold']); ?></td>
                        <td><strong>₹<?php echo number_format($month['revenue'], 2); ?></strong></td>
                    </tr>
                <?php endforeach; ?>
                <tr style="background: #f0f4ff; font-weight: bold;">
                    <td>TOTAL</td>
                    <td><?php echo number_format($total_monthly_orders); ?></td>
                    <td>-</td>
                    <td>-</td>
                    <td>₹<?php echo number_format($total_monthly_revenue, 2); ?></td>
                </tr>
            </tbody>
        </table>
    <?php endif; ?>

    <div class="footer">
        <p>Inventory Management System - Supplier Analytics Report</p>
        <p>This is a computer-generated document. No signature required.</p>
        <p>For questions or concerns, please contact your system administrator.</p>
    </div>
</body>
</html>
<?php
$html = ob_get_clean();

// Output as PDF using browser's print-to-PDF functionality
header('Content-Type: text/html; charset=utf-8');
echo $html;
echo '<script>window.print();</script>';
?>
