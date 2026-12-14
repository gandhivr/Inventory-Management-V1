<?php
session_start();
require_once 'config/database.php';
require_once 'includes/report-data.php';

// Check if user is logged in and is an admin
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header('Location: login.php');
    exit();
}

// Report period (default: last 90 days up to today, both days included).
// report_dates() only accepts real Y-m-d dates, so nothing else from the URL reaches the page.
[$start_date, $end_date] = report_dates($pdo, 90);
// Escaped copies for HTML attributes and links
$start_attr = htmlspecialchars($start_date, ENT_QUOTES, 'UTF-8');
$end_attr = htmlspecialchars($end_date, ENT_QUOTES, 'UTF-8');

// All numbers come from includes/report-data.php (the PDF / CSV / Excel exports use the same
// functions). Revenue = delivered (completed) orders; sales booked = all orders except cancelled.
try {
    $sales_data = report_daily($pdo, $start_date, $end_date);
    $top_products = report_top_products($pdo, $start_date, $end_date, 10);
    $top_suppliers = report_top_suppliers($pdo, $start_date, $end_date, 10);
    $top_buyers = report_top_buyers($pdo, $start_date, $end_date, 10);
    $summary = report_summary($pdo, $start_date, $end_date);
    $order_status = report_status_breakdown($pdo, $start_date, $end_date);
} catch (PDOException $e) {
    $error_message = "Error generating reports: " . $e->getMessage();
    $sales_data = [];
    $top_products = [];
    $top_suppliers = [];
    $top_buyers = [];
    $summary = report_empty_summary();
    $order_status = [];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reports - Admin Dashboard</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <link rel="stylesheet" href="css/base.css?v=4">
    <link rel="stylesheet" href="css/professional-admin.css?v=3">
    <style>
        body {
            background: var(--ec-bg, #f8fafc);
            color: var(--ec-text, #0f172a);
        }
        .reports-header {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 14px;
            box-shadow: 0 1px 3px rgba(15, 23, 42, 0.05);
        }
        .reports-header h1 {
            font-size: 1.7rem;
            font-weight: 700;
            color: #0f172a;
            margin: 0.4rem 0 0.25rem;
        }
        .reports-header .lead { color: #64748b; font-size: 0.98rem; }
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
        .stat-card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 14px;
            padding: 1.2rem;
            display: flex;
            align-items: center;
            gap: 0.9rem;
            box-shadow: 0 1px 3px rgba(15, 23, 42, 0.05);
            height: 100%;
        }
        .stat-card.highlight { border-left: 4px solid #2563eb; }
        .stat-icon {
            width: 44px;
            height: 44px;
            border-radius: 10px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 1.15rem;
            flex-shrink: 0;
        }
        .stat-icon.orders { background: #eff6ff; color: #2563eb; }
        .stat-icon.revenue { background: #ecfdf5; color: #059669; }
        .stat-icon.avg { background: #e0f2fe; color: #0284c7; }
        .stat-icon.customers { background: #fef3c7; color: #d97706; }
        .stat-icon.items { background: #ede9fe; color: #7c3aed; }
        .stat-number { font-size: 1.25rem; font-weight: 800; color: #0f172a; margin: 0; }
        .stat-info p { margin: 0; color: #64748b; font-size: 0.82rem; font-weight: 600; }
        .export-buttons {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 14px;
            padding: 1.25rem 1.5rem;
            box-shadow: 0 1px 3px rgba(15, 23, 42, 0.05);
        }
        .export-buttons h5 { color: #0f172a; font-weight: 700; }
        .export-btn {
            display: inline-flex;
            align-items: center;
            gap: 0.45rem;
            padding: 0.55rem 1.05rem;
            margin-right: 0.5rem;
            margin-bottom: 0.4rem;
            border-radius: 10px;
            border: 1px solid #cbd5e1;
            background: #f8fafc;
            color: #0f172a;
            font-weight: 600;
            font-size: 0.88rem;
            text-decoration: none;
            cursor: pointer;
        }
        .export-btn:hover { background: #eff6ff; border-color: #93c5fd; color: #1d4ed8; }
        .data-table-container {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 14px;
            overflow: hidden;
            box-shadow: 0 1px 3px rgba(15, 23, 42, 0.05);
            height: 100%;
        }
        .data-table-header {
            padding: 1rem 1.25rem;
            background: #f8fafc;
            border-bottom: 1px solid #e2e8f0;
            display: flex;
            align-items: center;
            justify-content: space-between;
        }
        .data-table-header h4 { margin: 0; font-size: 1.05rem; font-weight: 700; color: #0f172a; }
        .data-table-body { padding: 1rem 1.25rem; }
        .empty-state { text-align: center; padding: 2.5rem 1rem; color: #64748b; }
    </style>
</head>
<body>
    <?php include 'includes/navbar.php'; ?>

    <div class="container-fluid">
        <!-- Page Header -->
        <div class="reports-header p-4 mb-4">
            <div class="row align-items-center">
                <div class="col-md-8">
                    <a href="admin-dashboard.php" class="back-to-dashboard" title="Back to Dashboard">
                        <i class="fas fa-arrow-left" aria-hidden="true"></i>
                        <span>Back to Dashboard</span>
                    </a>
                    <h1><i class="fas fa-chart-line text-primary"></i> Business Reports</h1>
                    <p class="lead mb-0">Comprehensive business analytics and performance reports</p>
                </div>
                <div class="col-md-4">
                    <!-- Date Range Filter -->
                    <form method="GET" class="date-filter">
                        <div class="row g-2">
                            <div class="col-4">
                                <input type="date" name="start_date" class="form-control" value="<?php echo $start_attr; ?>">
                            </div>
                            <div class="col-4">
                                <input type="date" name="end_date" class="form-control" value="<?php echo $end_attr; ?>">
                            </div>
                            <div class="col-4">
                                <button type="submit" class="btn btn-primary w-100"><i class="fas fa-filter"></i></button>
                            </div>
                        </div>
                    </form>
                    <!-- Export Buttons -->
                    <div class="mt-2 d-flex gap-2">
                        <a href="admin-export-reports-pdf.php?start_date=<?php echo $start_attr; ?>&end_date=<?php echo $end_attr; ?>" target="_blank" class="btn btn-sm btn-outline-info flex-fill">
                            <i class="fas fa-file-pdf"></i> PDF
                        </a>
                        <a href="export-reports-csv.php?start_date=<?php echo $start_attr; ?>&end_date=<?php echo $end_attr; ?>&type=summary" class="btn btn-sm btn-outline-success flex-fill">
                            <i class="fas fa-file-csv"></i> CSV
                        </a>
                        <button onclick="window.print()" class="btn btn-sm btn-outline-secondary flex-fill">
                            <i class="fas fa-print"></i> Print
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <?php if (isset($error_message)): ?>
            <div class="alert alert-danger">
                <i class="fas fa-exclamation-triangle"></i> <?php echo htmlspecialchars($error_message); ?>
            </div>
        <?php endif; ?>

        <!-- Enhanced Summary Statistics -->
        <div class="row mb-5" style="gap: 2rem; justify-content: center;">
            <div class="col-lg-2 col-md-4 col-sm-6 mb-5">
                <div class="stat-card highlight" data-tooltip="Total number of orders in selected period">
                    <div class="stat-icon orders">
                        <i class="fas fa-shopping-cart"></i>
                    </div>
                    <div class="stat-info">
                        <h3 class="stat-number"><?php echo number_format($summary['total_orders']); ?></h3>
                        <p>Total Orders</p>
                    </div>
                </div>
            </div>
            <div class="col-lg-2 col-md-4 col-sm-6 mb-5">
                <div class="stat-card highlight" data-tooltip="Money from delivered (completed) orders in the selected period. Sales booked = all orders except cancelled.">
                    <div class="stat-icon revenue">
                        <i class="fas fa-dollar-sign"></i>
                    </div>
                    <div class="stat-info">
                        <h3 class="stat-number">₹<?php echo number_format($summary['total_revenue'], 2); ?></h3>
                        <p>Total Revenue (delivered orders)</p>
                        <small class="text-muted d-block">Sales booked: ₹<?php echo number_format($summary['sales_booked'], 2); ?></small>
                    </div>
                </div>
            </div>
            <div class="col-lg-2 col-md-4 col-sm-6 mb-5">
                <div class="stat-card" data-tooltip="Average value of a delivered order">
                    <div class="stat-icon avg">
                        <i class="fas fa-chart-line"></i>
                    </div>
                    <div class="stat-info">
                        <h3 class="stat-number">₹<?php echo number_format($summary['avg_order_value'], 2); ?></h3>
                        <p>Avg Order Value</p>
                    </div>
                </div>
            </div>
            <div class="col-lg-2 col-md-4 col-sm-6 mb-5">
                <div class="stat-card" data-tooltip="Number of unique customers">
                    <div class="stat-icon customers">
                        <i class="fas fa-users"></i>
                    </div>
                    <div class="stat-info">
                        <h3 class="stat-number"><?php echo number_format($summary['unique_customers']); ?></h3>
                        <p>Unique Customers</p>
                    </div>
                </div>
            </div>
            <div class="col-lg-2 col-md-4 col-sm-6 mb-5">
                <div class="stat-card" data-tooltip="Items in delivered orders">
                    <div class="stat-icon items">
                        <i class="fas fa-boxes"></i>
                    </div>
                    <div class="stat-info">
                        <h3 class="stat-number"><?php echo number_format($summary['total_items_sold']); ?></h3>
                        <p>Items Sold</p>
                    </div>
                </div>
            </div>
        </div>

        <!-- Export Buttons -->
        <div class="export-buttons mb-4">
            <h5 class="mb-3"><i class="fas fa-download"></i> Export Reports</h5>
            <a href="export-reports-excel.php?start_date=<?php echo $start_attr; ?>&end_date=<?php echo $end_attr; ?>&type=summary" class="export-btn">
                <i class="fas fa-file-excel"></i> Export to Excel
            </a>
            <a href="export-reports-csv.php?start_date=<?php echo $start_attr; ?>&end_date=<?php echo $end_attr; ?>&type=summary" class="export-btn">
                <i class="fas fa-file-csv"></i> Export to CSV
            </a>
            <button onclick="window.print()" class="export-btn">
                <i class="fas fa-print"></i> Print Report
            </button>
        </div>

        <!-- Reports Grid -->
        <div class="row">
            <!-- Sales Report -->
            <div class="col-lg-6 mb-4">
                <div class="data-table-container">
                    <div class="data-table-header">
                        <h4><i class="fas fa-chart-area"></i> Daily Sales Report</h4>
                        <small class="text-muted"><?php echo date('M j', strtotime($start_date)); ?> - <?php echo date('M j, Y', strtotime($end_date)); ?></small>
                    </div>
                    <div class="data-table-body">
                        <?php if (!empty($sales_data)): ?>
                            <div class="table-responsive">
                                <table class="table table-hover">
                                    <thead>
                                        <tr>
                                            <th><i class="fas fa-calendar-day"></i> Date</th>
                                            <th><i class="fas fa-shopping-cart"></i> Orders</th>
                                            <th><i class="fas fa-dollar-sign"></i> Revenue</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach (array_slice($sales_data, 0, 10) as $day): ?>
                                            <tr>
                                                <td><strong><?php echo date('M j', strtotime($day['date'])); ?></strong></td>
                                                <td><span class="badge bg-primary"><?php echo $day['orders_count']; ?></span></td>
                                                <td><strong class="text-success">₹<?php echo number_format($day['daily_revenue'], 2); ?></strong></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php else: ?>
                            <div class="empty-state">
                                <i class="fas fa-chart-line fa-3x text-muted mb-3"></i>
                                <p class="text-muted">No sales data available for the selected period.</p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Top Products -->
            <div class="col-lg-6 mb-4">
                <div class="data-table-container">
                    <div class="data-table-header">
                        <h4><i class="fas fa-trophy"></i> Top Selling Products</h4>
                        <small class="text-muted">Best performers</small>
                    </div>
                    <div class="data-table-body">
                        <?php if (!empty($top_products)): ?>
                            <div class="table-responsive">
                                <table class="table table-hover">
                                    <thead>
                                        <tr>
                                            <th><i class="fas fa-box"></i> Product</th>
                                            <th><i class="fas fa-chart-bar"></i> Sold</th>
                                            <th><i class="fas fa-money-bill-wave"></i> Revenue</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($top_products as $product): ?>
                                            <tr>
                                                <td>
                                                    <div>
                                                        <strong class="text-primary"><?php echo htmlspecialchars($product['name']); ?></strong>
                                                        <br><small class="text-muted">Unit: ₹<?php echo number_format($product['price'], 2); ?></small>
                                                    </div>
                                                </td>
                                                <td><span class="badge bg-warning"><?php echo $product['total_sold']; ?></span></td>
                                                <td><strong class="text-success">₹<?php echo number_format($product['revenue'], 2); ?></strong></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php else: ?>
                            <div class="empty-state">
                                <i class="fas fa-box-open fa-3x text-muted mb-3"></i>
                                <p class="text-muted">No product sales data available.</p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Top Suppliers -->
            <div class="col-lg-6 mb-4">
                <div class="data-table-container">
                    <div class="data-table-header">
                        <h4><i class="fas fa-industry"></i> Top Suppliers</h4>
                        <small class="text-muted">By revenue generated</small>
                    </div>
                    <div class="data-table-body">
                        <?php if (!empty($top_suppliers)): ?>
                            <div class="table-responsive">
                                <table class="table table-hover">
                                    <thead>
                                        <tr>
                                            <th><i class="fas fa-user-tie"></i> Supplier</th>
                                            <th><i class="fas fa-boxes"></i> Products</th>
                                            <th><i class="fas fa-chart-line"></i> Revenue</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($top_suppliers as $supplier): ?>
                                            <tr>
                                                <td>
                                                    <div>
                                                        <strong class="text-primary"><?php echo htmlspecialchars($supplier['supplier_name']); ?></strong>
                                                        <br><small class="text-muted"><i class="fas fa-envelope"></i> <?php echo htmlspecialchars($supplier['email'] ?? ''); // email column can be NULL ?></small>
                                                    </div>
                                                </td>
                                                <td><span class="badge bg-info"><?php echo $supplier['products_count']; ?></span></td>
                                                <td><strong class="text-success">₹<?php echo number_format($supplier['total_revenue'], 2); ?></strong></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php else: ?>
                            <div class="empty-state">
                                <i class="fas fa-industry fa-3x text-muted mb-3"></i>
                                <p class="text-muted">No supplier data available.</p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Top Buyers -->
            <div class="col-lg-6 mb-4">
                <div class="data-table-container">
                    <div class="data-table-header">
                        <h4><i class="fas fa-shopping-bag"></i> Top Buyers</h4>
                        <small class="text-muted">Best customers</small>
                    </div>
                    <div class="data-table-body">
                        <?php if (!empty($top_buyers)): ?>
                            <div class="table-responsive">
                                <table class="table table-hover">
                                    <thead>
                                        <tr>
                                            <th><i class="fas fa-user"></i> Buyer</th>
                                            <th><i class="fas fa-shopping-cart"></i> Orders</th>
                                            <th><i class="fas fa-dollar-sign"></i> Total Spent</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($top_buyers as $buyer): ?>
                                            <tr>
                                                <td>
                                                    <div>
                                                        <strong class="text-primary"><?php echo htmlspecialchars($buyer['buyer_name']); ?></strong>
                                                        <br><small class="text-muted">Avg: ₹<?php echo number_format($buyer['avg_order_value'], 2); ?></small>
                                                    </div>
                                                </td>
                                                <td><span class="badge bg-secondary"><?php echo $buyer['orders_count']; ?></span></td>
                                                <td><strong class="text-success">₹<?php echo number_format($buyer['total_spent'], 2); ?></strong></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php else: ?>
                            <div class="empty-state">
                                <i class="fas fa-users fa-3x text-muted mb-3"></i>
                                <p class="text-muted">No buyer data available.</p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>

        <!-- Order Status Distribution -->
        <?php if (!empty($order_status)): ?>
        <div class="row">
            <div class="col-12">
                <div class="data-table-container">
                    <div class="data-table-header">
                        <h4><i class="fas fa-pie-chart"></i> Order Status Distribution</h4>
                        <small class="text-muted">Order breakdown by status</small>
                    </div>
                    <div class="data-table-body">
                        <div class="row">
                            <?php
                            // One icon for each of the five order statuses (processing and shipped were missing)
                            $status_icons = ['completed' => 'check-circle', 'pending' => 'clock', 'processing' => 'spinner', 'shipped' => 'truck', 'cancelled' => 'times-circle'];
                            foreach ($order_status as $status):
                                // status column can be NULL; ?? '' avoids PHP 8.1 "Deprecated" warnings
                                $status_name = strtolower($status['status'] ?? '');
                            ?>
                                <div class="col-md-3 col-sm-6 mb-3">
                                    <div class="stat-card <?php echo $status_name; ?>">
                                        <div class="stat-icon <?php echo $status_name; ?>">
                                            <i class="fas fa-<?php echo $status_icons[$status_name] ?? 'info-circle'; ?>"></i>
                                        </div>
                                        <h3><?php echo $status['count']; ?></h3>
                                        <p><?php echo $status_name !== '' ? ucfirst($status_name) : 'Unknown'; ?></p>
                                        <small>₹<?php echo number_format($status['revenue'], 2); ?></small>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- Enhanced Export Options -->
        <div class="row mt-4">
            <div class="col-12">
                <div class="export-buttons">
                    <h5><i class="fas fa-download"></i> Export Reports</h5>
                    <div class="row">
                        <div class="col-md-6">
                            <h6 class="mb-3 text-primary">Quick Exports</h6>
                            <div class="d-flex flex-wrap gap-2 mb-3">
                                <button class="export-btn" onclick="window.print()">
                                    <i class="fas fa-print"></i> Print Report
                                </button>
                                <a href="export-reports-csv.php?start_date=<?php echo $start_attr; ?>&end_date=<?php echo $end_attr; ?>&type=summary" 
                                   class="export-btn">
                                    <i class="fas fa-file-csv"></i> Summary CSV
                                </a>
                                <a href="export-reports-excel.php?start_date=<?php echo $start_attr; ?>&end_date=<?php echo $end_attr; ?>&type=summary" 
                                   class="export-btn">
                                    <i class="fas fa-file-excel"></i> Summary Excel
                                </a>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <h6 class="mb-3 text-primary">Detailed Exports</h6>
                            <div class="dropdown">
                                <button class="export-btn dropdown-toggle" type="button" data-bs-toggle="dropdown">
                                    <i class="fas fa-file-csv"></i> Export CSV
                                </button>
                                <ul class="dropdown-menu">
                                    <li><a class="dropdown-item" href="export-reports-csv.php?start_date=<?php echo $start_attr; ?>&end_date=<?php echo $end_attr; ?>&type=sales">
                                        <i class="fas fa-chart-line"></i> Sales Report
                                    </a></li>
                                    <li><a class="dropdown-item" href="export-reports-csv.php?start_date=<?php echo $start_attr; ?>&end_date=<?php echo $end_attr; ?>&type=products">
                                        <i class="fas fa-box"></i> Products Report
                                    </a></li>
                                    <li><a class="dropdown-item" href="export-reports-csv.php?start_date=<?php echo $start_attr; ?>&end_date=<?php echo $end_attr; ?>&type=suppliers">
                                        <i class="fas fa-industry"></i> Suppliers Report
                                    </a></li>
                                    <li><a class="dropdown-item" href="export-reports-csv.php?start_date=<?php echo $start_attr; ?>&end_date=<?php echo $end_attr; ?>&type=buyers">
                                        <i class="fas fa-users"></i> Buyers Report
                                    </a></li>
                                    <li><a class="dropdown-item" href="export-reports-csv.php?start_date=<?php echo $start_attr; ?>&end_date=<?php echo $end_attr; ?>&type=orders">
                                        <i class="fas fa-shopping-cart"></i> Orders Report
                                    </a></li>
                                </ul>
                            </div>
                            <div class="dropdown ms-2">
                                <button class="btn btn-outline-success btn-sm dropdown-toggle" type="button" data-bs-toggle="dropdown">
                                    <i class="fas fa-file-excel"></i> Export Excel
                                </button>
                                <ul class="dropdown-menu">
                                    <li><a class="dropdown-item" href="export-reports-excel.php?start_date=<?php echo $start_attr; ?>&end_date=<?php echo $end_attr; ?>&type=sales">
                                        <i class="fas fa-chart-line"></i> Sales Report
                                    </a></li>
                                    <li><a class="dropdown-item" href="export-reports-excel.php?start_date=<?php echo $start_attr; ?>&end_date=<?php echo $end_attr; ?>&type=products">
                                        <i class="fas fa-box"></i> Products Report
                                    </a></li>
                                    <li><a class="dropdown-item" href="export-reports-excel.php?start_date=<?php echo $start_attr; ?>&end_date=<?php echo $end_attr; ?>&type=suppliers">
                                        <i class="fas fa-industry"></i> Suppliers Report
                                    </a></li>
                                    <li><a class="dropdown-item" href="export-reports-excel.php?start_date=<?php echo $start_attr; ?>&end_date=<?php echo $end_attr; ?>&type=buyers">
                                        <i class="fas fa-users"></i> Buyers Report
                                    </a></li>
                                    <li><a class="dropdown-item" href="export-reports-excel.php?start_date=<?php echo $start_attr; ?>&end_date=<?php echo $end_attr; ?>&type=orders">
                                        <i class="fas fa-shopping-cart"></i> Orders Report
                                    </a></li>
                                </ul>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="js/dashboard-common.js"></script>
    <script>
        function exportToCSV() {
            const btn = event.target;
            const originalText = btn.innerHTML;
            btn.innerHTML = '<span class="loading-spinner"></span> Generating CSV...';
            btn.disabled = true;
            
            // Simulate CSV generation
            setTimeout(() => {
                showNotification('CSV export would be generated here', 'info');
                btn.innerHTML = originalText;
                btn.disabled = false;
            }, 2000);
        }
        
        function exportToPDF() {
            const btn = event.target;
            const originalText = btn.innerHTML;
            btn.innerHTML = '<span class="loading-spinner"></span> Generating PDF...';
            btn.disabled = true;
            
            // Simulate PDF generation
            setTimeout(() => {
                showNotification('PDF export would be generated here', 'info');
                btn.innerHTML = originalText;
                btn.disabled = false;
            }, 2000);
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
            const cards = document.querySelectorAll('.stat-card, .report-card, .export-options');
            cards.forEach((card, index) => {
                card.style.opacity = '0';
                card.style.transform = 'translateY(20px)';
                
                setTimeout(() => {
                    card.style.transition = 'all 0.5s ease';
                    card.style.opacity = '1';
                    card.style.transform = 'translateY(0)';
                }, index * 100);
            });

            // Add tooltip functionality
            const tooltips = document.querySelectorAll('[data-tooltip]');
            tooltips.forEach(element => {
                element.classList.add('tooltip-custom');
            });
        });
    </script>
</body>
</html>