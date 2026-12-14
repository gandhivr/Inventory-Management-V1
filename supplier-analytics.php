<?php
session_start();
require_once 'config/database.php';
// Shared report queries (the CSV / PDF exports use the same functions)
require_once 'includes/report-data.php';
require_once 'includes/python-client.php';

// Check if user is logged in and is a supplier
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'supplier') {
    header('Location: login.php');
    exit();
}

$supplier_id = (int) $_SESSION['user_id'];

// Report period (default: last 90 days up to today, both days included).
// report_dates() only accepts real Y-m-d dates, so nothing else from the URL reaches the page.
[$start_date, $end_date] = report_dates($pdo, 90);
// Escaped copies for HTML attributes and links
$start_attr = htmlspecialchars($start_date, ENT_QUOTES, 'UTF-8');
$end_attr = htmlspecialchars($end_date, ENT_QUOTES, 'UTF-8');

// Only this seller's own items are counted (an order can contain items from several sellers).
// Revenue = delivered (completed) orders.
try {
    // Monthly sales trend, last 12 calendar months
    $monthly_data = report_seller_monthly($pdo, $supplier_id, 12);

    // Summary for the period (product counts are current stock, not dated)
    $summary = report_seller_summary($pdo, $supplier_id, $start_date, $end_date);

    // Top selling products in the period
    $top_selling = report_seller_top_products($pdo, $supplier_id, $start_date, $end_date, 10);

    // Recent orders; the amount is this seller's share of each order
    $recent_orders_data = report_seller_recent_orders($pdo, $supplier_id, 10);

    // Low Stock Alert
    $low_stock = $pdo->prepare("
        SELECT 
            id,
            name,
            stock_quantity,
            price
        FROM products 
        WHERE supplier_id = ? 
        AND is_deleted = 0
        AND stock_quantity <= 5
        ORDER BY stock_quantity ASC
    ");
    $low_stock->execute([$supplier_id]);
    $low_stock_products = $low_stock->fetchAll(PDO::FETCH_ASSOC);

    $py_forecast = py_supplier_forecast($pdo, $supplier_id);

} catch (PDOException $e) {
    $error_message = "Error loading analytics: " . $e->getMessage();
    $monthly_data = [];
    $summary = [
        'total_products' => 0,
        'in_stock_products' => 0,
        'out_of_stock_products' => 0,
        'total_items_sold' => 0,
        'total_revenue' => 0,
        'total_orders' => 0,
        'avg_order_value' => 0
    ];
    $top_selling = [];
    $recent_orders_data = [];
    $low_stock_products = [];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Supplier Analytics - Dashboard</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <link rel="stylesheet" href="css/base.css?v=4">
    <link rel="stylesheet" href="css/unified-dashboard.css?v=4">
</head>
<body>
    <?php include 'includes/navbar.php'; ?>

    <div class="container-fluid">
        <!-- Page Header -->
        <div class="analytics-header p-4 mb-4">
            <div class="row align-items-center">
                <div class="col-md-8">
                    <a href="supplier-dashboard.php" class="back-to-dashboard" title="Back to Dashboard">
                        <i class="fas fa-arrow-left" aria-hidden="true"></i>
                        <span>Back to Dashboard</span>
                    </a>
                    <h1><i class="fas fa-chart-bar text-primary"></i> Supplier Analytics</h1>
                    <p class="lead mb-0">Track your product performance and sales insights</p>
                </div>
                <div class="col-md-4">
                    <!-- Date Range Filter -->
                    <form method="GET" class="date-filter">
                        <div class="row g-2">
                            <div class="col-5">
                                <input type="date" name="start_date" class="form-control" value="<?php echo $start_attr; ?>">
                            </div>
                            <div class="col-5">
                                <input type="date" name="end_date" class="form-control" value="<?php echo $end_attr; ?>">
                            </div>
                            <div class="col-2">
                                <button type="submit" class="btn btn-primary"><i class="fas fa-filter"></i></button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <?php if (isset($error_message)): ?>
            <div class="alert alert-danger">
                <i class="fas fa-exclamation-triangle"></i> <?php echo htmlspecialchars($error_message); ?>
            </div>
        <?php endif; ?>

        <!-- Summary Statistics -->
        <div class="row mb-4">
            <div class="col-lg-2 col-md-4 col-sm-6 mb-3">
                <div class="stat-card" data-tooltip="Total products in your inventory">
                    <div class="stat-icon products">
                        <i class="fas fa-boxes"></i>
                    </div>
                    <div class="stat-info">
                        <h3><?php echo number_format($summary['total_products']); ?></h3>
                        <p>Total Products</p>
                    </div>
                </div>
            </div>
            <div class="col-lg-2 col-md-4 col-sm-6 mb-3">
                <div class="stat-card highlight" data-tooltip="Money from your items in delivered (completed) orders in the selected period">
                    <div class="stat-icon revenue">
                        <i class="fas fa-dollar-sign"></i>
                    </div>
                    <div class="stat-info">
                        <h3>₹<?php echo number_format($summary['total_revenue'], 2); ?></h3>
                        <p>Total Revenue (delivered orders)</p>
                    </div>
                </div>
            </div>
            <div class="col-lg-2 col-md-4 col-sm-6 mb-3">
                <div class="stat-card highlight" data-tooltip="Total orders received">
                    <div class="stat-icon orders">
                        <i class="fas fa-shopping-cart"></i>
                    </div>
                    <div class="stat-info">
                        <h3><?php echo number_format($summary['total_orders']); ?></h3>
                        <p>Total Orders</p>
                    </div>
                </div>
            </div>
            <div class="col-lg-2 col-md-4 col-sm-6 mb-3">
                <div class="stat-card" data-tooltip="Your items in delivered orders in the selected period">
                    <div class="stat-icon items">
                        <i class="fas fa-chart-line"></i>
                    </div>
                    <div class="stat-info">
                        <h3><?php echo number_format($summary['total_items_sold']); ?></h3>
                        <p>Items Sold</p>
                    </div>
                </div>
            </div>
            <div class="col-lg-2 col-md-4 col-sm-6 mb-3">
                <div class="stat-card" data-tooltip="Products currently in stock">
                    <div class="stat-icon stock">
                        <i class="fas fa-warehouse"></i>
                    </div>
                    <div class="stat-info">
                        <h3><?php echo number_format($summary['in_stock_products']); ?></h3>
                        <p>In Stock</p>
                    </div>
                </div>
            </div>
            <div class="col-lg-2 col-md-4 col-sm-6 mb-3">
                <div class="stat-card <?php echo $summary['out_of_stock_products'] > 0 ? 'alert-card' : ''; ?>" data-tooltip="Products out of stock">
                    <div class="stat-icon out-stock">
                        <i class="fas fa-exclamation-triangle"></i>
                    </div>
                    <div class="stat-info">
                        <h3><?php echo number_format($summary['out_of_stock_products']); ?></h3>
                        <p>Out of Stock</p>
                    </div>
                </div>
            </div>
        </div>

        <!-- Charts Row -->
        <div class="row mb-4">
            <!-- Sales Trend Chart -->
            <div class="col-lg-8 mb-4">
                <div class="chart-card">
                    <div class="chart-header">
                        <h5><i class="fas fa-chart-area"></i> Sales Trend (Last 12 Months)</h5>
                        <div class="chart-controls">
                            <button class="btn btn-sm btn-outline-primary" onclick="toggleChartType('salesChart')">
                                <i class="fas fa-exchange-alt"></i>
                            </button>
                        </div>
                    </div>
                    <div class="chart-container">
                        <canvas id="salesChart"></canvas>
                    </div>
                </div>
            </div>

            <!-- Product Distribution -->
            <div class="col-lg-4 mb-4">
                <div class="chart-card">
                    <div class="chart-header">
                        <h5><i class="fas fa-pie-chart"></i> Stock Status</h5>
                    </div>
                    <div class="chart-container">
                        <canvas id="stockChart"></canvas>
                    </div>
                </div>
            </div>
        </div>

        <!-- Data Tables Row -->
        <div class="row mb-4">
            <!-- Top Selling Products -->
            <div class="col-lg-6 mb-4">
                <div class="analytics-table">
                    <div class="table-header">
                        <h5><i class="fas fa-trophy"></i> Top Selling Products</h5>
                    </div>
                    <div class="table-responsive">
                        <table class="table">
                            <thead>
                                <tr>
                                    <th>Product</th>
                                    <th>Sold</th>
                                    <th>Revenue</th>
                                    <th>Orders</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($top_selling as $index => $product): ?>
                                    <tr>
                                        <td>
                                            <div class="d-flex align-items-center">
                                                <div class="rank-badge"><?php echo $index + 1; ?></div>
                                                <div class="ms-2">
                                                    <strong><?php echo htmlspecialchars($product['name']); ?></strong>
                                                    <br><small class="text-muted">₹<?php echo number_format($product['price'], 2); ?></small>
                                                </div>
                                            </div>
                                        </td>
                                        <td><strong><?php echo number_format($product['quantity_sold']); ?></strong></td>
                                        <td><strong>₹<?php echo number_format($product['revenue'], 2); ?></strong></td>
                                        <td><?php echo $product['order_count']; ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                <?php if (empty($top_selling)): ?>
                                    <tr>
                                        <td colspan="4" class="text-center text-muted">No sales data available for selected period</td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- Recent Orders -->
            <div class="col-lg-6 mb-4">
                <div class="analytics-table">
                    <div class="table-header">
                        <h5><i class="fas fa-clock"></i> Recent Orders</h5>
                    </div>
                    <div class="table-responsive">
                        <table class="table">
                            <thead>
                                <tr>
                                    <th>Order</th>
                                    <th>Buyer</th>
                                    <th>Status</th>
                                    <!-- Your items only; the order can also contain other sellers' items -->
                                    <th>Your Amount</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($recent_orders_data as $order): ?>
                                    <tr>
                                        <td>
                                            <strong>#<?php echo $order['id']; ?></strong>
                                            <br><small class="text-muted"><?php echo date('M j, Y', strtotime($order['created_at'])); ?></small>
                                        </td>
                                        <td><?php echo htmlspecialchars($order['buyer_name']); ?></td>
                                        <td>
                                            <?php
                                            // One badge colour for each of the 5 order statuses in the database.
                                            // Before, anything not listed (like 'shipped') fell through to red 'danger',
                                            // so a shipped order looked like a cancelled one.
                                            $status_colors = [
                                                'pending' => 'warning',
                                                'processing' => 'info',
                                                'shipped' => 'primary',
                                                'completed' => 'success',
                                                'cancelled' => 'danger'
                                            ];
                                            // The status column allows NULL, and ucfirst(NULL) prints a "Deprecated" notice,
                                            // so use an empty string instead and show it as "Unknown" in grey
                                            $order_status = $order['status'] ?? '';
                                            ?>
                                            <span class="badge bg-<?php echo $status_colors[$order_status] ?? 'secondary'; ?>">
                                                <?php echo $order_status !== '' ? ucfirst($order_status) : 'Unknown'; ?>
                                            </span>
                                        </td>
                                        <td><strong>₹<?php echo number_format($order['total_amount'], 2); ?></strong></td>
                                    </tr>
                                <?php endforeach; ?>
                                <?php if (empty($recent_orders_data)): ?>
                                    <tr>
                                        <td colspan="4" class="text-center text-muted">No recent orders</td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- Low Stock Alert -->
        <?php if (!empty($low_stock_products)): ?>
        <div class="row mb-4">
            <div class="col-12">
                <div class="alert-card low-stock-alert">
                    <div class="alert-header">
                        <h5><i class="fas fa-exclamation-triangle"></i> Low Stock Alert</h5>
                    </div>
                    <div class="alert-content">
                        <div class="row">
                            <?php foreach ($low_stock_products as $product): ?>
                                <div class="col-md-3 col-sm-6 mb-3">
                                    <div class="low-stock-item">
                                        <h6><?php echo htmlspecialchars($product['name']); ?></h6>
                                        <p class="stock-level">Stock: <span class="text-danger"><?php echo $product['stock_quantity']; ?></span></p>
                                        <p class="price">Price: ₹<?php echo number_format($product['price'], 2); ?></p>
                                        <a href="update-product.php?id=<?php echo $product['id']; ?>" class="btn btn-sm btn-warning">
                                            <i class="fas fa-edit"></i> Update Stock
                                        </a>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- Export Options -->
        <div class="row mb-4">
            <div class="col-12">
                <div class="table-card">
                    <div class="table-header">
                        <h5><i class="fas fa-robot text-primary"></i> AI Demand &amp; Restock Forecast</h5>
                        <span class="badge <?php echo (($py_forecast['powered_by'] ?? 'php') === 'python') ? 'bg-primary' : 'bg-secondary'; ?>">
                            <?php echo (($py_forecast['powered_by'] ?? 'php') === 'python') ? 'Python Analytics' : 'Standard Estimate'; ?>
                        </span>
                    </div>
                    <?php
                        $fc_summary = $py_forecast['summary'] ?? [];
                        $fc_items = array_slice($py_forecast['items'] ?? [], 0, 10);
                    ?>
                    <?php if (!empty($fc_items)): ?>
                        <div class="px-3 pt-2 pb-1 d-flex flex-wrap gap-3 small text-muted">
                            <span><strong>Critical SKUs:</strong> <?php echo (int) ($fc_summary['critical_count'] ?? 0); ?></span>
                            <span><strong>Recommended Reorder Units:</strong> <?php echo number_format((int) ($fc_summary['total_recommended_units'] ?? 0)); ?></span>
                            <span><strong>Est. Restock Budget:</strong> ₹<?php echo number_format((float) ($fc_summary['estimated_restock_value'] ?? 0), 2); ?></span>
                        </div>
                        <div class="table-responsive">
                            <table class="table table-hover mb-0">
                                <thead>
                                    <tr>
                                        <th>Product</th>
                                        <th>Stock</th>
                                        <th>Sold (30d)</th>
                                        <th>Daily Velocity</th>
                                        <th>Days Left</th>
                                        <th>Trend</th>
                                        <th>Suggested Reorder</th>
                                        <th>Urgency</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($fc_items as $fc):
                                        $urg = (string) ($fc['urgency'] ?? 'Healthy');
                                        $urg_key = strtolower($urg);
                                        $urg_cls = ($urg_key === 'critical') ? 'bg-danger' : ((str_contains($urg_key, 'reorder') || $urg_key === 'soon') ? 'bg-warning text-dark' : ((str_contains($urg_key, 'slow') || $urg_key === 'watch') ? 'bg-info text-dark' : 'bg-success'));
                                        $trend = (string) ($fc['trend'] ?? 'Steady');
                                        $trend_key = strtolower($trend);
                                        $trend_icon = ($trend_key === 'rising') ? 'fa-arrow-trend-up text-success' : (($trend_key === 'cooling' || $trend_key === 'falling') ? 'fa-arrow-trend-down text-danger' : 'fa-minus text-muted');
                                    ?>
                                        <tr>
                                            <td><a href="update-product.php?id=<?php echo (int) $fc['id']; ?>"><?php echo htmlspecialchars((string) $fc['name']); ?></a></td>
                                            <td><?php echo (int) $fc['stock']; ?></td>
                                            <td><?php echo (int) $fc['sold_30d']; ?></td>
                                            <td><?php echo number_format((float) $fc['daily_velocity'], 2); ?>/day</td>
                                            <td><?php echo $fc['days_until_stockout'] !== null ? number_format((float) $fc['days_until_stockout'], 1) . 'd' : 'Stable'; ?></td>
                                            <td><i class="fas <?php echo $trend_icon; ?>"></i> <?php echo htmlspecialchars(ucfirst($trend)); ?></td>
                                            <td><strong>+<?php echo (int) $fc['recommended_reorder']; ?></strong></td>
                                            <td><span class="badge <?php echo $urg_cls; ?>"><?php echo htmlspecialchars(ucfirst($urg)); ?></span></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php else: ?>
                        <p class="text-muted p-3 mb-0">Add products to generate demand velocity and restock forecasts.</p>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="row">
            <div class="col-12">
                <div class="export-options p-3">
                    <h6><i class="fas fa-download"></i> Export Analytics</h6>
                    <div class="btn-group">
                        <button class="btn btn-outline-primary btn-sm" onclick="window.print()">
                            <i class="fas fa-print"></i> Print Report
                        </button>
                        <a href="supplier-export-excel.php" class="btn btn-outline-success btn-sm">
                            <i class="fas fa-file-excel"></i> Export Excel (.xlsx)
                        </a>
                        <a href="supplier-export-analytics-csv.php?start_date=<?php echo $start_attr; ?>&end_date=<?php echo $end_attr; ?>" class="btn btn-outline-success btn-sm">
                            <i class="fas fa-file-csv"></i> Export CSV
                        </a>
                        <a href="supplier-export-analytics-pdf.php?start_date=<?php echo $start_attr; ?>&end_date=<?php echo $end_attr; ?>" target="_blank" class="btn btn-outline-info btn-sm">
                            <i class="fas fa-file-pdf"></i> Export PDF
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="js/dashboard-common.js"></script>
    <script>
        // Chart.js Configuration
        Chart.defaults.font.family = 'Inter, sans-serif';
        Chart.defaults.color = '#6c757d';

        // Sales Trend Chart
        const salesCtx = document.getElementById('salesChart').getContext('2d');
        const salesChart = new Chart(salesCtx, {
            type: 'line',
            data: {
                labels: <?php echo json_encode(array_column($monthly_data, 'month')); ?>,
                datasets: [{
                    label: 'Revenue',
                    data: <?php echo json_encode(array_column($monthly_data, 'revenue')); ?>,
                    borderColor: '#667eea',
                    backgroundColor: 'rgba(102, 126, 234, 0.1)',
                    borderWidth: 3,
                    fill: true,
                    tension: 0.4
                }, {
                    label: 'Orders',
                    data: <?php echo json_encode(array_column($monthly_data, 'orders')); ?>,
                    borderColor: '#48bb78',
                    backgroundColor: 'rgba(72, 187, 120, 0.1)',
                    borderWidth: 2,
                    yAxisID: 'y1'
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                scales: {
                    y: {
                        type: 'linear',
                        display: true,
                        position: 'left',
                        title: {
                            display: true,
                            text: 'Revenue (₹)'
                        }
                    },
                    y1: {
                        type: 'linear',
                        display: true,
                        position: 'right',
                        title: {
                            display: true,
                            text: 'Orders'
                        },
                        grid: {
                            drawOnChartArea: false,
                        },
                    }
                }
            }
        });

        // Stock Status Chart
        const stockCtx = document.getElementById('stockChart').getContext('2d');
        const stockChart = new Chart(stockCtx, {
            type: 'doughnut',
            data: {
                labels: ['In Stock', 'Out of Stock'],
                datasets: [{
                    data: [
                        <?php echo $summary['in_stock_products']; ?>,
                        <?php echo $summary['out_of_stock_products']; ?>
                    ],
                    backgroundColor: [
                        '#48bb78',
                        '#f56565'
                    ],
                    borderWidth: 2,
                    borderColor: '#fff'
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: {
                        position: 'bottom'
                    }
                }
            }
        });

        // Utility Functions
        function toggleChartType(chartId) {
            const chart = window[chartId];
            if (chart) {
                const currentType = chart.config.type;
                const newType = currentType === 'line' ? 'bar' : 'line';
                
                chart.config.type = newType;
                chart.update();
                
                DashboardUtils.showNotification(`Chart type changed to ${newType}`, 'success');
            }
        }


    </script>
</body>
</html>