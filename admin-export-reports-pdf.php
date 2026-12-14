<?php
session_start();
require_once 'config/database.php';
require_once 'includes/report-data.php';

// Check if user is logged in and is an admin
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header('Location: login.php');
    exit();
}

$admin_name = $_SESSION['username'];

// Report period (default: last 90 days up to today, both days included; only real Y-m-d dates)
[$start_date, $end_date] = report_dates($pdo, 90);

// Same functions as reports.php, so the PDF always shows the page's numbers.
// Revenue = delivered (completed) orders; sales booked = all orders except cancelled.
try {
    $sales_data = report_daily($pdo, $start_date, $end_date, 30);
    $top_products = report_top_products($pdo, $start_date, $end_date, 15);
    $top_suppliers = report_top_suppliers($pdo, $start_date, $end_date, 10);
    $top_buyers = report_top_buyers($pdo, $start_date, $end_date, 10);
    $summary = report_summary($pdo, $start_date, $end_date);
    $order_status = report_status_breakdown($pdo, $start_date, $end_date);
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
            border-bottom: 3px solid #3b82f6;
            padding-bottom: 20px;
        }
        .header h1 {
            color: #3b82f6;
            margin: 0;
        }
        .header p {
            margin: 5px 0;
            color: #666;
        }
        .summary {
            background: #eff6ff;
            padding: 20px;
            border-radius: 8px;
            margin-bottom: 30px;
            border-left: 4px solid #3b82f6;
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
            color: #3b82f6;
            font-size: 24px;
        }
        .summary-item p {
            margin: 5px 0 0 0;
            color: #666;
            font-size: 11px;
        }
        .section-title {
            color: #3b82f6;
            border-bottom: 2px solid #3b82f6;
            padding-bottom: 10px;
            margin: 30px 0 15px 0;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 15px;
        }
        th {
            background: #3b82f6;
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
        <h1>📊 Business Reports</h1>
        <p><strong>Administrator:</strong> <?php echo htmlspecialchars($admin_name); ?></p>
        <p><strong>Period:</strong> <?php echo date('M j, Y', strtotime($start_date)); ?> - <?php echo date('M j, Y', strtotime($end_date)); ?></p>
        <p><strong>Generated:</strong> <?php echo date('F j, Y g:i A'); ?></p>
    </div>

    <div class="summary">
        <h3 style="margin: 0 0 15px 0; color: #3b82f6;">📈 Executive Summary</h3>
        <div class="summary-grid">
            <div class="summary-item">
                <h3><?php echo number_format($summary['total_orders']); ?></h3>
                <p>Total Orders</p>
            </div>
            <div class="summary-item">
                <h3>₹<?php echo number_format($summary['total_revenue'], 2); ?></h3>
                <p>Total Revenue (delivered orders)</p>
            </div>
            <div class="summary-item">
                <h3>₹<?php echo number_format($summary['sales_booked'], 2); ?></h3>
                <p>Sales Booked (all except cancelled)</p>
            </div>
            <div class="summary-item">
                <h3>₹<?php echo number_format($summary['avg_order_value'], 2); ?></h3>
                <p>Avg Order Value (delivered)</p>
            </div>
            <div class="summary-item">
                <h3><?php echo number_format($summary['unique_customers']); ?></h3>
                <p>Unique Customers</p>
            </div>
            <div class="summary-item">
                <h3><?php echo number_format($summary['total_items_sold']); ?></h3>
                <p>Items Sold (delivered)</p>
            </div>
            <div class="summary-item">
                <h3><?php echo number_format($summary['completed_orders']); ?></h3>
                <p>Completed</p>
            </div>
            <div class="summary-item">
                <h3><?php echo number_format($summary['pending_orders']); ?></h3>
                <p>Pending</p>
            </div>
            <!-- Processing and shipped orders were not shown before -->
            <div class="summary-item">
                <h3><?php echo number_format($summary['processing_orders']); ?></h3>
                <p>Processing</p>
            </div>
            <div class="summary-item">
                <h3><?php echo number_format($summary['shipped_orders']); ?></h3>
                <p>Shipped</p>
            </div>
            <div class="summary-item">
                <h3><?php echo number_format($summary['cancelled_orders']); ?></h3>
                <p>Cancelled</p>
            </div>
        </div>
    </div>

    <h2 class="section-title">📦 Order Status Distribution</h2>
    <table>
        <thead>
            <tr>
                <th>Status</th>
                <th>Count</th>
                <!-- Order value per status; only the Completed row is revenue -->
                <th>Order Value</th>
                <th>Percentage</th>
            </tr>
        </thead>
        <tbody>
            <?php 
            $total_status_orders = array_sum(array_column($order_status, 'count'));
            foreach ($order_status as $status): 
                $percentage = $total_status_orders > 0 ? ($status['count'] / $total_status_orders) * 100 : 0;
                // status column can be NULL; ?? '' avoids PHP 8.1 "Deprecated" warnings
                $status_name = strtolower($status['status'] ?? '');
            ?>
                <tr>
                    <td>
                        <span class="status-badge status-<?php echo $status_name; ?>">
                            <?php echo $status_name !== '' ? ucfirst($status_name) : 'Unknown'; ?>
                        </span>
                    </td>
                    <td><strong><?php echo number_format($status['count']); ?></strong></td>
                    <td>₹<?php echo number_format($status['revenue'], 2); ?></td>
                    <td><?php echo number_format($percentage, 1); ?>%</td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>

    <h2 class="section-title">🏆 Top Selling Products</h2>
    <table>
        <thead>
            <tr>
                <th>Rank</th>
                <th>Product Name</th>
                <th>Unit Price</th>
                <th>Quantity Sold</th>
                <th>Revenue</th>
                <th>Orders</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($top_products as $index => $product): ?>
                <tr <?php echo $index < 3 ? 'class="highlight"' : ''; ?>>
                    <td><strong><?php echo $index + 1; ?></strong></td>
                    <td><?php echo htmlspecialchars($product['name']); ?></td>
                    <td>₹<?php echo number_format($product['price'], 2); ?></td>
                    <td><strong><?php echo number_format($product['total_sold']); ?></strong></td>
                    <td><strong>₹<?php echo number_format($product['revenue'], 2); ?></strong></td>
                    <td><?php echo $product['order_count']; ?></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>

    <div class="page-break"></div>

    <h2 class="section-title">👥 Top Suppliers</h2>
    <table>
        <thead>
            <tr>
                <th>Rank</th>
                <th>Supplier Name</th>
                <th>Email</th>
                <th>Products</th>
                <th>Items Sold</th>
                <th>Revenue</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($top_suppliers as $index => $supplier): ?>
                <tr <?php echo $index < 3 ? 'class="highlight"' : ''; ?>>
                    <td><strong><?php echo $index + 1; ?></strong></td>
                    <td><?php echo htmlspecialchars($supplier['supplier_name']); ?></td>
                    <td style="font-size: 9px;"><?php echo htmlspecialchars($supplier['email'] ?? ''); // email column can be NULL ?></td>
                    <td><?php echo number_format($supplier['products_count']); ?></td>
                    <td><?php echo number_format($supplier['total_items_sold']); ?></td>
                    <td><strong>₹<?php echo number_format($supplier['total_revenue'], 2); ?></strong></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>

    <h2 class="section-title">🛍️ Top Buyers</h2>
    <table>
        <thead>
            <tr>
                <th>Rank</th>
                <th>Buyer Name</th>
                <th>Email</th>
                <th>Orders</th>
                <th>Total Spent</th>
                <th>Avg Order</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($top_buyers as $index => $buyer): ?>
                <tr <?php echo $index < 3 ? 'class="highlight"' : ''; ?>>
                    <td><strong><?php echo $index + 1; ?></strong></td>
                    <td><?php echo htmlspecialchars($buyer['buyer_name']); ?></td>
                    <td style="font-size: 9px;"><?php echo htmlspecialchars($buyer['email'] ?? ''); // email column can be NULL ?></td>
                    <td><?php echo number_format($buyer['orders_count']); ?></td>
                    <td><strong>₹<?php echo number_format($buyer['total_spent'], 2); ?></strong></td>
                    <td>₹<?php echo number_format($buyer['avg_order_value'], 2); ?></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>

    <h2 class="section-title">📅 Daily Sales Report (Last 30 Days)</h2>
    <table>
        <thead>
            <tr>
                <th>Date</th>
                <th>Total Orders</th>
                <th>Completed</th>
                <th>Pending</th>
                <!-- Processing and shipped columns added so the status columns add up to Total Orders -->
                <th>Processing</th>
                <th>Shipped</th>
                <th>Cancelled</th>
                <th>Revenue</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($sales_data as $day): ?>
                <tr>
                    <td><strong><?php echo date('M j, Y', strtotime($day['date'])); ?></strong></td>
                    <td><?php echo $day['orders_count']; ?></td>
                    <td><?php echo $day['completed_count']; ?></td>
                    <td><?php echo $day['pending_count']; ?></td>
                    <td><?php echo $day['processing_count']; ?></td>
                    <td><?php echo $day['shipped_count']; ?></td>
                    <td><?php echo $day['cancelled_count']; ?></td>
                    <td><strong>₹<?php echo number_format($day['daily_revenue'], 2); ?></strong></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>

    <div class="footer">
        <p>Inventory Management System - Business Reports</p>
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
