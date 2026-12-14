<?php
session_start();
require_once 'config/database.php';
// Shared report queries (same numbers as analytics.php)
require_once 'includes/report-data.php';

// Check if user is logged in and is an admin
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header('Location: login.php');
    exit();
}

$admin_name = $_SESSION['username'];

try {
    // Revenue = delivered (completed) orders, last 12 calendar months, newest month first
    $monthly_revenue = array_reverse(report_monthly_revenue($pdo, 12));

    // Top products by revenue from delivered orders in the last 3 months
    [$three_months_start, $today] = report_last_months($pdo, 3);
    $top_products = report_top_products($pdo, $three_months_start, $today, 15, 'revenue');

    // Supplier revenue of all time (each supplier's own items in delivered orders)
    $supplier_performance = report_top_suppliers($pdo, null, null, 10);

    // Orders per status in the last 3 months (only the completed row is revenue)
    $order_analytics = report_status_breakdown($pdo, $three_months_start, $today);

    // Store-wide totals of all time (avg_order_value = average delivered order)
    $overall_stats = report_overall($pdo);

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
            border-bottom: 3px solid #06b6d4;
            padding-bottom: 20px;
        }
        .header h1 {
            color: #06b6d4;
            margin: 0;
        }
        .header p {
            margin: 5px 0;
            color: #666;
        }
        .summary {
            background: #ecfeff;
            padding: 20px;
            border-radius: 8px;
            margin-bottom: 30px;
            border-left: 4px solid #06b6d4;
        }
        .summary-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 15px;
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
            color: #06b6d4;
            font-size: 24px;
        }
        .summary-item p {
            margin: 5px 0 0 0;
            color: #666;
            font-size: 12px;
        }
        .section-title {
            color: #06b6d4;
            border-bottom: 2px solid #06b6d4;
            padding-bottom: 10px;
            margin: 30px 0 15px 0;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 15px;
        }
        th {
            background: #06b6d4;
            color: white;
            padding: 10px;
            text-align: left;
            font-weight: bold;
            font-size: 11px;
        }
        td {
            padding: 8px 10px;
            border-bottom: 1px solid #e5e7eb;
            font-size: 10px;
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
            font-size: 10px;
            border-top: 1px solid #e5e7eb;
            padding-top: 15px;
        }
        .page-break {
            page-break-after: always;
        }
        .status-badge {
            padding: 3px 8px;
            border-radius: 4px;
            font-size: 10px;
            font-weight: bold;
        }
        .status-completed { background: #d1fae5; color: #065f46; }
        .status-pending { background: #fef3c7; color: #92400e; }
        .status-processing { background: #dbeafe; color: #1e40af; }
        /* shipped was missing, so shipped orders had an unstyled badge */
        .status-shipped { background: #ede9fe; color: #5b21b6; }
        .status-cancelled { background: #fee2e2; color: #991b1b; }
    </style>
</head>
<body>
    <div class="header">
        <h1>📊 System Analytics Report</h1>
        <p><strong>Administrator:</strong> <?php echo htmlspecialchars($admin_name); ?></p>
        <p><strong>Generated:</strong> <?php echo date('F j, Y g:i A'); ?></p>
    </div>

    <div class="summary">
        <h3 style="margin: 0 0 15px 0; color: #06b6d4;">📈 System Overview</h3>
        <div class="summary-grid">
            <div class="summary-item">
                <h3><?php echo number_format($overall_stats['total_buyers']); ?></h3>
                <p>Total Buyers</p>
            </div>
            <div class="summary-item">
                <h3><?php echo number_format($overall_stats['total_suppliers']); ?></h3>
                <p>Total Suppliers</p>
            </div>
            <div class="summary-item">
                <h3><?php echo number_format($overall_stats['total_products']); ?></h3>
                <p>Total Products</p>
            </div>
            <div class="summary-item">
                <h3><?php echo number_format($overall_stats['total_orders']); ?></h3>
                <p>Total Orders</p>
            </div>
            <div class="summary-item">
                <h3>₹<?php echo number_format($overall_stats['total_revenue'], 2); ?></h3>
                <p>Total Revenue (delivered orders)</p>
            </div>
            <div class="summary-item">
                <h3>₹<?php echo number_format($overall_stats['sales_booked'], 2); ?></h3>
                <p>Sales Booked (all except cancelled)</p>
            </div>
            <div class="summary-item">
                <h3><?php echo number_format($overall_stats['completed_orders']); ?></h3>
                <p>Completed Orders</p>
            </div>
            <div class="summary-item">
                <h3><?php echo number_format($overall_stats['pending_orders']); ?></h3>
                <p>Pending Orders</p>
            </div>
            <!-- Processing and shipped orders were not shown before -->
            <div class="summary-item">
                <h3><?php echo number_format($overall_stats['processing_orders']); ?></h3>
                <p>Processing Orders</p>
            </div>
            <div class="summary-item">
                <h3><?php echo number_format($overall_stats['shipped_orders']); ?></h3>
                <p>Shipped Orders</p>
            </div>
            <!-- Revenue divided by delivered orders (it used to be divided by all orders, cancelled included) -->
            <div class="summary-item">
                <h3>₹<?php echo number_format($overall_stats['avg_order_value'], 2); ?></h3>
                <p>Avg Order Value (delivered)</p>
            </div>
        </div>
    </div>

    <h2 class="section-title">📦 Order Analytics by Status (Last 3 Months)</h2>
    <table>
        <thead>
            <tr>
                <th>Status</th>
                <th>Count</th>
                <th>Average Amount</th>
                <!-- Order value per status; only the Completed row is revenue -->
                <th>Total Value</th>
                <th>Percentage</th>
            </tr>
        </thead>
        <tbody>
            <?php 
            $total_status_orders = array_sum(array_column($order_analytics, 'count'));
            foreach ($order_analytics as $order): 
                $percentage = $total_status_orders > 0 ? ($order['count'] / $total_status_orders) * 100 : 0;
                // status column can be NULL; ?? '' avoids PHP 8.1 "Deprecated" warnings
                $status_name = strtolower($order['status'] ?? '');
            ?>
                <tr>
                    <td>
                        <span class="status-badge status-<?php echo $status_name; ?>">
                            <?php echo $status_name !== '' ? ucfirst($status_name) : 'Unknown'; ?>
                        </span>
                    </td>
                    <td><strong><?php echo number_format($order['count']); ?></strong></td>
                    <td>₹<?php echo number_format($order['avg_amount'], 2); ?></td>
                    <td><strong>₹<?php echo number_format($order['total_revenue'], 2); ?></strong></td>
                    <td><?php echo number_format($percentage, 1); ?>%</td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>

    <h2 class="section-title">🏆 Top Products by Revenue (Last 3 Months)</h2>
    <table>
        <thead>
            <tr>
                <th>Rank</th>
                <th>Product Name</th>
                <th>Revenue</th>
                <th>Quantity Sold</th>
                <th>Orders</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($top_products as $index => $product): ?>
                <tr <?php echo $index < 3 ? 'class="highlight"' : ''; ?>>
                    <td><strong><?php echo $index + 1; ?></strong></td>
                    <td><?php echo htmlspecialchars($product['name']); ?></td>
                    <td><strong>₹<?php echo number_format($product['revenue'], 2); ?></strong></td>
                    <td><?php echo number_format($product['quantity_sold']); ?></td>
                    <td><?php echo $product['orders_count']; ?></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>

    <div class="page-break"></div>

    <h2 class="section-title">👥 Supplier Performance (All Time, delivered orders)</h2>
    <table>
        <thead>
            <tr>
                <th>Rank</th>
                <th>Supplier Name</th>
                <th>Products</th>
                <th>Items Sold</th>
                <th>Revenue</th>
                <th>Orders</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($supplier_performance as $index => $supplier): ?>
                <tr <?php echo $index < 3 ? 'class="highlight"' : ''; ?>>
                    <td><strong><?php echo $index + 1; ?></strong></td>
                    <td><?php echo htmlspecialchars($supplier['supplier_name']); ?></td>
                    <td><?php echo number_format($supplier['products_count']); ?></td>
                    <td><?php echo number_format($supplier['items_sold']); ?></td>
                    <td><strong>₹<?php echo number_format($supplier['revenue'], 2); ?></strong></td>
                    <td><?php echo number_format($supplier['orders_received']); ?></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>

    <h2 class="section-title">📅 Monthly Revenue Trend (Last 12 Months)</h2>
    <table>
        <thead>
            <tr>
                <th>Month</th>
                <th>Orders</th>
                <th>Revenue</th>
            </tr>
        </thead>
        <tbody>
            <?php 
            $total_monthly_revenue = 0;
            $total_monthly_orders = 0;
            foreach ($monthly_revenue as $month): 
                $total_monthly_revenue += $month['revenue'];
                $total_monthly_orders += $month['orders'];
            ?>
                <tr>
                    <td><strong><?php echo date('F Y', strtotime($month['month'] . '-01')); ?></strong></td>
                    <td><?php echo number_format($month['orders']); ?></td>
                    <td><strong>₹<?php echo number_format($month['revenue'], 2); ?></strong></td>
                </tr>
            <?php endforeach; ?>
            <tr style="background: #ecfeff; font-weight: bold;">
                <td>TOTAL</td>
                <td><?php echo number_format($total_monthly_orders); ?></td>
                <td>₹<?php echo number_format($total_monthly_revenue, 2); ?></td>
            </tr>
        </tbody>
    </table>

    <div class="footer">
        <p>Inventory Management System - Admin Analytics Report</p>
        <p>This is a computer-generated document. No signature required.</p>
        <p>Confidential - For internal use only</p>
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
