<?php
// Start session to access $_SESSION superglobal
session_start();
// Include file to access $pdo database object
require_once 'config/database.php';
// Shared report queries (the CSV / PDF exports use the same functions)
require_once 'includes/report-data.php';

// Check session variables with isset() and logical operators
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    // Send HTTP redirect header
    header('Location: login.php');
    // Stop script execution
    exit();
}

// Try-catch block for exception handling
try {
    // Revenue = delivered (completed) orders, per month for the last 12 calendar months
    $monthly_revenue = report_monthly_revenue($pdo, 12);

    // Supplier revenue of all time: each supplier's own items in delivered orders.
    // (Before, a LEFT JOIN condition on orders still let the items of every order through,
    // so cancelled and pending orders were counted as revenue.)
    $supplier_performance = report_top_suppliers($pdo, null, null, 10);

    // Chart: the same suppliers, only those with revenue
    $category_performance = [];
    foreach ($supplier_performance as $supplier) {
        if ($supplier['revenue'] > 0) {
            $category_performance[] = ['category' => $supplier['supplier_name']] + $supplier;
        }
    }

    // Query with DATE_SUB() function for date calculations
    $user_growth = $pdo->query("
        SELECT 
            DATE_FORMAT(created_at, '%Y-%m') as month,
            role,
            COUNT(*) as new_users
        FROM users 
        WHERE created_at >= DATE_SUB(NOW(), INTERVAL 12 MONTH)
        GROUP BY DATE_FORMAT(created_at, '%Y-%m'), role
        ORDER BY month ASC, role
    ")->fetchAll(PDO::FETCH_ASSOC);

    // Orders per status in the last 3 months (only the completed row is revenue)
    [$three_months_start, $today] = report_last_months($pdo, 3);
    $order_analytics = report_status_breakdown($pdo, $three_months_start, $today);

    // Top products by revenue from delivered orders in the last 3 months
    $top_products_revenue = report_top_products($pdo, $three_months_start, $today, 10, 'revenue');

    // New users, orders and products of the last 7 days (amounts in ₹)
    $recent_activity = report_recent_activity($pdo, 7, 20);

// Catch PDOException class for database errors
} catch (PDOException $e) {
    // String concatenation with . operator
    $error_message = "Error loading analytics: " . $e->getMessage();
    // Assign empty arrays to variables
    $monthly_revenue = [];
    $category_performance = [];
    $user_growth = [];
    $order_analytics = [];
    $top_products_revenue = [];
    $supplier_performance = [];
    $recent_activity = [];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Analytics Dashboard - Admin Panel</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <link rel="stylesheet" href="css/base.css?v=4">
    <link rel="stylesheet" href="css/professional-admin.css?v=3">
    <style>
        body {
            background: var(--ec-bg, #f8fafc);
            color: var(--ec-text, #0f172a);
        }
        .analytics-header {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 14px;
            box-shadow: 0 1px 3px rgba(15, 23, 42, 0.05);
        }
        .analytics-header h1 {
            font-size: 1.7rem;
            font-weight: 700;
            color: #0f172a;
            margin: 0.4rem 0 0.25rem;
        }
        .analytics-header .lead {
            color: #64748b;
            font-size: 0.98rem;
        }
        .back-to-dashboard {
            display: inline-flex;
            align-items: center;
            gap: 0.4rem;
            color: #2563eb;
            text-decoration: none;
            font-weight: 600;
            font-size: 0.9rem;
        }
        .back-to-dashboard:hover { color: #1d4ed8; text-decoration: underline; }
        .chart-card, .analytics-table, .activity-feed {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 14px;
            padding: 1.25rem 1.5rem;
            box-shadow: 0 1px 3px rgba(15, 23, 42, 0.05);
            height: 100%;
        }
        .chart-header, .table-header, .activity-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding-bottom: 0.85rem;
            margin-bottom: 1rem;
            border-bottom: 1px solid #f1f5f9;
        }
        .chart-header h5, .table-header h5, .activity-header h5 {
            margin: 0;
            font-weight: 700;
            color: #0f172a;
            font-size: 1.05rem;
        }
        .chart-container {
            position: relative;
            height: 310px;
            width: 100%;
        }
        .rank-badge {
            width: 28px;
            height: 28px;
            border-radius: 8px;
            background: #eff6ff;
            color: #2563eb;
            font-weight: 700;
            font-size: 0.82rem;
            display: inline-flex;
            align-items: center;
            justify-content: center;
        }
        .activity-timeline {
            display: flex;
            flex-direction: column;
            gap: 0.85rem;
        }
        .activity-item {
            display: flex;
            align-items: flex-start;
            gap: 0.9rem;
            padding: 0.85rem 1rem;
            border-radius: 10px;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
        }
        .activity-icon {
            width: 36px;
            height: 36px;
            border-radius: 10px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            background: #eff6ff;
            color: #2563eb;
        }
        .activity-icon.activity-new-order { background: #ecfdf5; color: #059669; }
        .activity-icon.activity-new-product { background: #fef3c7; color: #d97706; }
        .activity-title { font-weight: 700; color: #0f172a; font-size: 0.92rem; }
        .activity-description { color: #475569; font-size: 0.88rem; }
        .activity-meta { display: flex; gap: 0.85rem; margin-top: 0.25rem; font-size: 0.78rem; color: #64748b; }
        .loading-spinner {
            display: inline-block;
            width: 14px;
            height: 14px;
            border: 2px solid rgba(37, 99, 235, 0.25);
            border-top-color: #2563eb;
            border-radius: 50%;
            animation: spin 0.7s linear infinite;
        }
        @keyframes spin { to { transform: rotate(360deg); } }
    </style>
</head>
<body>
    <?php include 'includes/navbar.php'; ?>

    <div class="container-fluid">
        <!-- Page Header -->
        <div class="analytics-header p-4 mb-4">
            <div class="row align-items-center">
                <div class="col-md-8">
                    <a href="admin-dashboard.php" class="back-to-dashboard" title="Back to Dashboard">
                        <i class="fas fa-arrow-left" aria-hidden="true"></i>
                        <span>Back to Dashboard</span>
                    </a>
                    <h1><i class="fas fa-chart-line text-primary"></i> Advanced Analytics</h1>
                    <p class="lead mb-0">Interactive charts and business intelligence insights</p>
                </div>
                <div class="col-md-4 text-end">
                    <div class="btn-group">
                        <button class="btn btn-outline-primary" onclick="refreshCharts()">
                            <i class="fas fa-sync-alt"></i> Refresh
                        </button>
                        <button class="btn btn-outline-secondary" onclick="window.print()">
                            <i class="fas fa-print"></i> Print
                        </button>
                        <a href="admin-export-analytics-csv.php" class="btn btn-outline-success">
                            <i class="fas fa-file-csv"></i> CSV
                        </a>
                        <a href="admin-export-analytics-pdf.php" target="_blank" class="btn btn-outline-info">
                            <i class="fas fa-file-pdf"></i> PDF
                        </a>
                    </div>
                </div>
            </div>
        </div>

        <!-- Conditional statement with isset() function -->
        <?php if (isset($error_message)): ?>
            <div class="alert alert-danger">
                <i class="fas fa-exclamation-triangle"></i> <?php echo htmlspecialchars($error_message); ?>
            </div>
        <?php endif; ?>

        <!-- Charts Row 1 -->
        <div class="row mb-4">
            <!-- Revenue Trend Chart -->
            <div class="col-lg-8 mb-4">
                <div class="chart-card">
                    <div class="chart-header">
                        <h5><i class="fas fa-chart-area"></i> Revenue Trend (Last 12 Months)</h5>
                        <div class="chart-controls">
                            <button class="btn btn-sm btn-outline-primary" onclick="toggleChartType('revenueChart')">
                                <i class="fas fa-exchange-alt"></i>
                            </button>
                        </div>
                    </div>
                    <div class="chart-container">
                        <canvas id="revenueChart"></canvas>
                    </div>
                </div>
            </div>

            <!-- Order Status Distribution -->
            <div class="col-lg-4 mb-4">
                <div class="chart-card">
                    <div class="chart-header">
                        <h5><i class="fas fa-pie-chart"></i> Order Status</h5>
                    </div>
                    <div class="chart-container">
                        <canvas id="orderStatusChart"></canvas>
                    </div>
                </div>
            </div>
        </div>

        <!-- Charts Row 2 -->
        <div class="row mb-4">
            <!-- Supplier Performance -->
            <div class="col-lg-6 mb-4">
                <div class="chart-card">
                    <div class="chart-header">
                        <h5><i class="fas fa-chart-bar"></i> Supplier Performance</h5>
                    </div>
                    <div class="chart-container">
                        <canvas id="categoryChart"></canvas>
                    </div>
                </div>
            </div>

            <!-- User Growth -->
            <div class="col-lg-6 mb-4">
                <div class="chart-card">
                    <div class="chart-header">
                        <h5><i class="fas fa-users"></i> User Growth</h5>
                    </div>
                    <div class="chart-container">
                        <canvas id="userGrowthChart"></canvas>
                    </div>
                </div>
            </div>
        </div>

        <!-- Data Tables Row -->
        <div class="row mb-4">
            <!-- Top Products -->
            <div class="col-lg-6 mb-4">
                <div class="analytics-table">
                    <div class="table-header">
                        <h5><i class="fas fa-trophy"></i> Top Products by Revenue</h5>
                    </div>
                    <div class="table-responsive">
                        <table class="table">
                            <thead>
                                <tr>
                                    <th>Product</th>
                                    <th>Revenue</th>
                                    <th>Sold</th>
                                    <th>Orders</th>
                                </tr>
                            </thead>
                            <tbody>
                                <!-- foreach loop with index variable -->
                                <?php foreach ($top_products_revenue as $index => $product): ?>
                                    <tr>
                                        <td>
                                            <div class="d-flex align-items-center">
                                                <!-- Arithmetic operation: $index + 1 -->
                                                <div class="rank-badge"><?php echo $index + 1; ?></div>
                                                <div class="ms-2">
                                                    <!-- Array access with square brackets -->
                                                    <strong><?php echo htmlspecialchars($product['name']); ?></strong>
                                                </div>
                                            </div>
                                        </td>
                                        <!-- number_format() function with 2 decimal places -->
                                        <td><strong>₹<?php echo number_format($product['revenue'], 2); ?></strong></td>
                                        <td><?php echo number_format($product['quantity_sold']); ?></td>
                                        <td><?php echo $product['orders_count']; ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- Supplier Performance -->
            <div class="col-lg-6 mb-4">
                <div class="analytics-table">
                    <div class="table-header">
                        <h5><i class="fas fa-industry"></i> Supplier Performance</h5>
                    </div>
                    <div class="table-responsive">
                        <table class="table">
                            <thead>
                                <tr>
                                    <th>Supplier</th>
                                    <th>Products</th>
                                    <th>Revenue</th>
                                    <th>Orders</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($supplier_performance as $index => $supplier): ?>
                                    <tr>
                                        <td>
                                            <div class="d-flex align-items-center">
                                                <div class="rank-badge"><?php echo $index + 1; ?></div>
                                                <div class="ms-2">
                                                    <strong><?php echo htmlspecialchars($supplier['supplier_name']); ?></strong>
                                                </div>
                                            </div>
                                        </td>
                                        <td><?php echo $supplier['products_count']; ?></td>
                                        <td><strong>₹<?php echo number_format($supplier['revenue'], 2); ?></strong></td>
                                        <td><?php echo $supplier['orders_received']; ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- Recent Activity -->
        <div class="row">
            <div class="col-12">
                <div class="activity-feed">
                    <div class="activity-header">
                        <h5><i class="fas fa-clock"></i> Recent Activity (Last 7 Days)</h5>
                    </div>
                    <div class="activity-timeline">
                        <?php foreach ($recent_activity as $activity): ?>
                            <div class="activity-item">
                                <div class="activity-icon activity-<?php echo strtolower(str_replace(' ', '-', $activity['activity_type'])); ?>">
                                    <i class="fas fa-<?php 
                                        echo $activity['activity_type'] === 'New User' ? 'user-plus' : 
                                             ($activity['activity_type'] === 'New Order' ? 'shopping-cart' : 'box');
                                    ?>"></i>
                                </div>
                                <div class="activity-content">
                                    <div class="activity-title"><?php echo $activity['activity_type']; ?></div>
                                    <div class="activity-description"><?php echo htmlspecialchars($activity['description']); ?></div>
                                    <div class="activity-meta">
                                        <!-- strtotime() converts string to timestamp, date() formats output -->
                                        <span class="activity-time"><?php echo date('M j, g:i A', strtotime($activity['activity_date'])); ?></span>
                                        <!-- ?? '' because for orders this is the status column, which can be NULL -->
                                        <span class="activity-info"><?php echo htmlspecialchars($activity['additional_info'] ?? ''); ?></span>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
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

        // Revenue Trend Chart
        const revenueCtx = document.getElementById('revenueChart').getContext('2d');
        const revenueChart = new Chart(revenueCtx, {
            type: 'line',
            data: {
                labels: <?php echo json_encode(array_column($monthly_revenue, 'month')); ?>,
                datasets: [{
                    label: 'Revenue',
                    data: <?php echo json_encode(array_column($monthly_revenue, 'revenue')); ?>,
                    borderColor: '#667eea',
                    backgroundColor: 'rgba(102, 126, 234, 0.1)',
                    borderWidth: 3,
                    fill: true,
                    tension: 0.4
                }, {
                    label: 'Orders',
                    data: <?php echo json_encode(array_column($monthly_revenue, 'orders')); ?>,
                    borderColor: '#764ba2',
                    backgroundColor: 'rgba(118, 75, 162, 0.1)',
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
                },
                plugins: {
                    legend: {
                        display: true,
                        position: 'top'
                    }
                }
            }
        });

        // Order Status Chart
        const statusCtx = document.getElementById('orderStatusChart').getContext('2d');
        const orderStatusChart = new Chart(statusCtx, {
            type: 'doughnut',
            data: {
                labels: <?php echo json_encode(array_column($order_analytics, 'status')); ?>,
                datasets: [{
                    data: <?php echo json_encode(array_column($order_analytics, 'count')); ?>,
                    // Colour chosen by status name, not by position, so each of the five statuses
                    // (including processing and shipped) always gets its own colour
                    backgroundColor: <?php
                        $status_colors = ['completed' => '#28a745', 'pending' => '#ffc107', 'processing' => '#17a2b8', 'shipped' => '#6f42c1', 'cancelled' => '#dc3545'];
                        echo json_encode(array_map(function ($row) use ($status_colors) {
                            return $status_colors[$row['status'] ?? ''] ?? '#6c757d';
                        }, $order_analytics));
                    ?>,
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

        // Supplier Performance Chart (renamed from category)
        const categoryCtx = document.getElementById('categoryChart').getContext('2d');
        const categoryChart = new Chart(categoryCtx, {
            type: 'bar',
            data: {
                labels: <?php echo json_encode(array_column($category_performance, 'category')); ?>,
                datasets: [{
                    label: 'Revenue',
                    data: <?php echo json_encode(array_column($category_performance, 'revenue')); ?>,
                    backgroundColor: 'rgba(102, 126, 234, 0.8)',
                    borderColor: '#667eea',
                    borderWidth: 1
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                scales: {
                    y: {
                        beginAtZero: true,
                        title: {
                            display: true,
                            text: 'Revenue (₹)'
                        }
                    }
                }
            }
        });

        // User Growth Chart
        const userGrowthCtx = document.getElementById('userGrowthChart').getContext('2d');
        
        // Process user growth data
        const userGrowthData = <?php echo json_encode($user_growth); ?>;
        const months = [...new Set(userGrowthData.map(item => item.month))];
        const roles = [...new Set(userGrowthData.map(item => item.role))];
        
        const datasets = roles.map((role, index) => {
            const colors = ['#28a745', '#007bff', '#ffc107'];
            return {
                label: role.charAt(0).toUpperCase() + role.slice(1),
                data: months.map(month => {
                    const item = userGrowthData.find(d => d.month === month && d.role === role);
                    return item ? item.new_users : 0;
                }),
                backgroundColor: colors[index] || '#6c757d',
                borderColor: colors[index] || '#6c757d',
                borderWidth: 1
            };
        });

        const userGrowthChart = new Chart(userGrowthCtx, {
            type: 'bar',
            data: {
                labels: months,
                datasets: datasets
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                scales: {
                    x: {
                        stacked: true
                    },
                    y: {
                        stacked: true,
                        beginAtZero: true,
                        title: {
                            display: true,
                            text: 'New Users'
                        }
                    }
                }
            }
        });

        // Utility Functions
        function refreshCharts() {
            // Show loading spinner
            const refreshBtn = document.querySelector('[onclick="refreshCharts()"]');
            const originalText = refreshBtn.innerHTML;
            refreshBtn.innerHTML = '<span class="loading-spinner"></span> Refreshing...';
            refreshBtn.disabled = true;
            
            // Simulate loading then reload
            setTimeout(() => {
                location.reload();
            }, 1000);
        }



        function toggleChartType(chartId) {
            const chart = window[chartId];
            if (chart) {
                const currentType = chart.config.type;
                const newType = currentType === 'line' ? 'bar' : 'line';
                
                chart.config.type = newType;
                chart.update();
                
                // Show notification
                showNotification(`Chart type changed to ${newType}`, 'success');
            }
        }

        function showNotification(message, type = 'info') {
            const notification = document.createElement('div');
            notification.className = `alert alert-${type} position-fixed`;
            notification.style.cssText = 'top: 20px; right: 20px; z-index: 9999; min-width: 300px;';
            notification.innerHTML = `
                <i class="fas fa-${type === 'success' ? 'check-circle' : 'info-circle'}"></i>
                ${message}
                <button type="button" class="btn-close ms-2" onclick="this.parentElement.remove()"></button>
            `;
            
            document.body.appendChild(notification);
            
            // Auto remove after 3 seconds
            setTimeout(() => {
                if (notification.parentElement) {
                    notification.remove();
                }
            }, 3000);
        }

        // Add fade-in animation to cards
        document.addEventListener('DOMContentLoaded', function() {
            const cards = document.querySelectorAll('.chart-card, .analytics-table, .activity-feed');
            cards.forEach((card, index) => {
                card.style.opacity = '0';
                card.style.transform = 'translateY(20px)';
                
                setTimeout(() => {
                    card.style.transition = 'all 0.5s ease';
                    card.style.opacity = '1';
                    card.style.transform = 'translateY(0)';
                }, index * 100);
            });
        });
    </script>
</body>
</html>