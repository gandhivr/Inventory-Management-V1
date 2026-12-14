<?php
// Start session to access $_SESSION superglobal
session_start();
// Include file to access $pdo database object
require_once 'config/database.php';
require_once 'includes/address-helpers.php';
ensureOrderShippingColumns($pdo);

// Check session variables with isset() and logical operators
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    // Send HTTP redirect header
    header('Location: login.php');
    // Stop script execution
    exit();
}

// Try-catch block for exception handling
try {
    // PDO query() method executes SQL with multiple JOINs
    $stmt = $pdo->query("
        SELECT 
            o.id,
            o.total_amount,          -- Total monetary value of the order
            o.status,                -- Order status (pending, completed, cancelled, etc.)
            o.created_at,            -- Timestamp when order was placed
            u.username as buyer_name, -- Customer's username for display
            COALESCE(NULLIF(o.shipping_name, ''), NULLIF(u.name, ''), u.username) as recipient_name,
            COALESCE(NULLIF(o.shipping_phone, ''), bp.phone, '') as delivery_phone,
            COALESCE(NULLIF(o.shipping_address, ''), bp.address, '') as delivery_address,
            
            -- GROUP_CONCAT: Combines multiple order items into a single readable string
            -- Format: 'Product Name (Quantity × Price)' separated by newlines
            -- This creates a preview of all items in the order for quick viewing
            GROUP_CONCAT(
                CONCAT(p.name, ' (', oi.quantity, ' × $', oi.price, ')')
                SEPARATOR '\n'
            ) as items,
            
            -- COUNT: Total number of individual items in this order
            -- Useful for displaying item count badges and order complexity
            COUNT(oi.id) as item_count
            
        FROM orders o 
        
        -- INNER JOIN: Get customer information (required - every order must have a user)
        JOIN users u ON o.user_id = u.id 
        LEFT JOIN buyer_profile bp ON u.id = bp.user_id
        
        -- LEFT JOIN: Get order items (optional - handles orders with no items gracefully)
        -- LEFT JOIN ensures orders appear even if they have no associated items
        LEFT JOIN order_items oi ON o.id = oi.order_id 
        
        -- LEFT JOIN: Get product details for each order item
        -- LEFT JOIN handles cases where products might be deleted but orders remain
        LEFT JOIN products p ON oi.product_id = p.id 
        GROUP BY o.id 
        ORDER BY o.created_at DESC
    ");
    
    // fetchAll() method returns array of associative arrays
    $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Second PDO query with SQL aggregate functions
    // COALESCE(..., 0): SUM() over zero orders and AVG() with no completed orders return NULL,
    // and number_format(NULL) prints a "Deprecated" notice on PHP 8.1+, so NULL becomes 0
    $stmt = $pdo->query("
        SELECT
            COUNT(*) as total_orders,
            -- SQL CASE statements for conditional counting
            COALESCE(SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END), 0) as completed_orders,
            COALESCE(SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END), 0) as pending_orders,
            -- 'processing' and 'shipped' are valid statuses too, so they get their own counters
            COALESCE(SUM(CASE WHEN status = 'processing' THEN 1 ELSE 0 END), 0) as processing_orders,
            COALESCE(SUM(CASE WHEN status = 'shipped' THEN 1 ELSE 0 END), 0) as shipped_orders,
            COALESCE(SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END), 0) as cancelled_orders,
            -- SQL SUM() and AVG() aggregate functions
            COALESCE(SUM(CASE WHEN status = 'completed' THEN total_amount ELSE 0 END), 0) as total_revenue,
            COALESCE(AVG(CASE WHEN status = 'completed' THEN total_amount ELSE NULL END), 0) as avg_order_value
        FROM orders
    ");
    $stats = $stmt->fetch(PDO::FETCH_ASSOC);

// Catch PDOException class for database errors
} catch (PDOException $e) {
    // Assign empty array to variable
    $orders = [];
    
    // Assign associative array with default values
    $stats = [
        'total_orders' => 0,
        'completed_orders' => 0,
        'pending_orders' => 0,
        'processing_orders' => 0,
        'shipped_orders' => 0,
        'cancelled_orders' => 0,
        'total_revenue' => 0,
        'avg_order_value' => 0
    ];
    
    // Optional: error_log() function writes to server error log
    // error_log("Admin Orders Database Error: " . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Orders - Inventory Management System</title>
    <!-- Bootstrap 5 CSS framework for responsive design and UI components -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- Font Awesome icons library for UI icons -->
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <!-- Unified Dashboard CSS -->
    <link rel="stylesheet" href="css/professional-admin.css?v=3">
    <style>
        body {
            background: var(--ec-bg, #f8fafc);
            color: var(--ec-text, #0f172a);
        }
        .container {
            max-width: 1360px;
            margin: 0 auto;
            padding: 1.5rem 1.25rem 3rem;
        }
        .page-header {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 14px;
            padding: 1.4rem 1.75rem;
            margin-bottom: 1.5rem;
            box-shadow: 0 1px 3px rgba(15, 23, 42, 0.05);
        }
        .page-header h2 {
            margin: 0;
            font-size: 1.6rem;
            font-weight: 700;
            color: #0f172a;
        }
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(175px, 1fr));
            gap: 1rem;
            margin-bottom: 1.5rem;
        }
        .stats-grid .stat-card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-top: 3px solid #2563eb;
            border-radius: 14px;
            padding: 1.15rem 1.25rem;
            box-shadow: 0 1px 3px rgba(15, 23, 42, 0.05);
        }
        .stats-grid .stat-card.completed { border-top-color: #059669; }
        .stats-grid .stat-card.pending { border-top-color: #d97706; }
        .stats-grid .stat-card.processing { border-top-color: #0284c7; }
        .stats-grid .stat-card.shipped { border-top-color: #7c3aed; }
        .stats-grid .stat-card.cancelled { border-top-color: #dc2626; }
        .stats-grid .stat-card.revenue { border-top-color: #059669; }
        .stats-grid .stat-card.average { border-top-color: #2563eb; }
        .stats-grid .stat-card h3 {
            margin: 0 0 0.35rem;
            font-size: 0.85rem;
            font-weight: 600;
            color: #64748b;
            text-transform: uppercase;
            letter-spacing: 0.04em;
        }
        .stats-grid .stat-value {
            font-size: 1.65rem;
            font-weight: 800;
            color: #0f172a;
            line-height: 1.2;
        }
        .stats-grid .stat-card small {
            color: #64748b;
            font-size: 0.8rem;
        }
        .orders-table-card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 14px;
            overflow: hidden;
            box-shadow: 0 1px 3px rgba(15, 23, 42, 0.05);
        }
        .orders-table-header {
            padding: 1.15rem 1.5rem;
            border-bottom: 1px solid #e2e8f0;
            background: #f8fafc;
        }
        .orders-table-header h3 {
            margin: 0;
            font-size: 1.1rem;
            font-weight: 700;
            color: #0f172a;
        }
        .table-wrapper { overflow-x: auto; }
        .orders-table {
            width: 100%;
            border-collapse: collapse;
        }
        .orders-table th {
            background: #f8fafc;
            color: #475569;
            font-size: 0.78rem;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            font-weight: 700;
            padding: 0.85rem 1rem;
            text-align: left;
            border-bottom: 1px solid #e2e8f0;
        }
        .orders-table td {
            padding: 0.9rem 1rem;
            border-bottom: 1px solid #f1f5f9;
            vertical-align: middle;
            color: #0f172a;
            font-size: 0.92rem;
        }
        .orders-table tbody tr:hover { background: #f8fafc; }
        .order-id { font-weight: 700; color: #2563eb; }
        .customer-name { font-weight: 600; color: #0f172a; }
        .items-preview {
            max-width: 280px;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            color: #334155;
            font-size: 0.88rem;
        }
        .item-count {
            display: inline-block;
            margin-top: 0.25rem;
            padding: 0.15rem 0.5rem;
            background: #f1f5f9;
            color: #475569;
            border-radius: 999px;
            font-size: 0.75rem;
            font-weight: 600;
        }
        .amount { font-weight: 700; color: #059669; }
        .status-badge {
            display: inline-block;
            padding: 0.28rem 0.7rem;
            border-radius: 999px;
            font-size: 0.78rem;
            font-weight: 700;
        }
        .status-badge.pending { background: #fef3c7; color: #92400e; }
        .status-badge.processing { background: #e0f2fe; color: #075985; }
        .status-badge.shipped { background: #ede9fe; color: #5b21b6; }
        .status-badge.completed { background: #d1fae5; color: #065f46; }
        .status-badge.cancelled { background: #fee2e2; color: #991b1b; }
        .order-date { color: #64748b; font-size: 0.82rem; }
        .action-buttons {
            display: flex;
            flex-wrap: wrap;
            gap: 0.4rem;
        }
        .action-buttons .btn {
            padding: 0.35rem 0.7rem;
            font-size: 0.8rem;
            font-weight: 600;
            border-radius: 8px;
            text-decoration: none;
            border: 1px solid transparent;
        }
        .btn-view { background: #eff6ff; color: #1d4ed8; border-color: #bfdbfe; }
        .btn-view:hover { background: #dbeafe; color: #1e40af; }
        .btn-edit { background: #f0fdf4; color: #15803d; border-color: #bbf7d0; }
        .btn-edit:hover { background: #dcfce7; color: #166534; }
        .btn-delete { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }
        .btn-delete:hover { background: #fee2e2; color: #991b1b; }
        .no-orders {
            text-align: center;
            padding: 3rem 1rem;
            color: #64748b;
        }
    </style>
</head>
<body>
    <?php include 'includes/navbar.php'; ?>
    <div class="container">

        <main class="fade-in">
            <?php // Result of a delete (delete-order.php sends ?success= or ?error=)
            foreach (['success' => ['#166534', '#f0fdf4', '#bbf7d0', 'fa-circle-check'], 'error' => ['#991b1b', '#fef2f2', '#fecaca', 'fa-circle-exclamation']] as $ao_type => $ao_c):
                if (isset($_GET[$ao_type]) && is_string($_GET[$ao_type]) && $_GET[$ao_type] !== ''): ?>
                <div role="<?php echo $ao_type === 'error' ? 'alert' : 'status'; ?>" style="display:flex;gap:.6rem;align-items:center;margin:0 0 1rem;padding:.8rem 1rem;border-radius:10px;border:1px solid <?php echo $ao_c[2]; ?>;background:<?php echo $ao_c[1]; ?>;color:<?php echo $ao_c[0]; ?>;font-weight:600;">
                    <i class="fas <?php echo $ao_c[3]; ?>" aria-hidden="true"></i>
                    <span><?php echo htmlspecialchars($_GET[$ao_type], ENT_QUOTES, 'UTF-8'); ?></span>
                </div>
            <?php endif; endforeach; ?>
            <!-- Page Header -->
            <div class="page-header">
                <h2>Manage Orders</h2>
            </div>

            <!-- ===================================================================
                 STATISTICS DASHBOARD: Key Business Metrics Display
                 ===================================================================
                 This section displays critical order statistics in an attractive grid layout
                 Each card shows a different metric with visual styling and animations -->
            <div class="stats-grid">
                
                <!-- TOTAL ORDERS CARD: Shows complete order count across all statuses -->
                <div class="stat-card total slide-in-up">
                    <h3>Total Orders</h3>
                    <!-- Array access with square brackets -->
                    <div class="stat-value"><?php echo $stats['total_orders']; ?></div>
                    <small>All time orders</small>
                </div>

                <div class="stat-card completed slide-in-up" style="animation-delay: 0.1s;">
                    <h3>Completed</h3>
                    <div class="stat-value"><?php echo $stats['completed_orders']; ?></div>
                    <small>Successfully fulfilled</small>
                </div>

                <div class="stat-card pending slide-in-up" style="animation-delay: 0.2s;">
                    <h3>Pending</h3>
                    <div class="stat-value"><?php echo $stats['pending_orders']; ?></div>
                    <small>Awaiting processing</small>
                </div>

                <!-- PROCESSING and SHIPPED CARDS: the two in-progress statuses, so all five order statuses are counted -->
                <div class="stat-card processing slide-in-up" style="animation-delay: 0.2s;">
                    <h3>Processing</h3>
                    <div class="stat-value"><?php echo $stats['processing_orders']; ?></div>
                    <small>Being prepared</small>
                </div>

                <div class="stat-card shipped slide-in-up" style="animation-delay: 0.3s;">
                    <h3>Shipped</h3>
                    <div class="stat-value"><?php echo $stats['shipped_orders']; ?></div>
                    <small>On the way</small>
                </div>

                <!-- CANCELLED ORDERS CARD: Shows failed/rejected orders -->
                <div class="stat-card cancelled slide-in-up" style="animation-delay: 0.3s;">
                    <h3>Cancelled</h3>
                    <!-- Display cancelled orders count -->
                    <!-- Helps track order failure rate and customer satisfaction -->
                    <div class="stat-value"><?php echo $stats['cancelled_orders']; ?></div>
                    <small>Cancelled orders</small>
                </div>

                <!-- REVENUE CARD: Shows total monetary value from completed orders -->
                <div class="stat-card revenue slide-in-up" style="animation-delay: 0.4s;">
                    <h3>Total Revenue</h3>
                    <!-- Display formatted revenue amount -->
                    <!-- number_format() adds thousands separators for readability -->
                    <!-- Only includes revenue from completed orders (actual money received) -->
                    <div class="stat-value">₹<?php echo number_format($stats['total_revenue'], 0); ?></div>
                    <small>Completed orders only</small>
                </div>

                <!-- AVERAGE ORDER VALUE CARD: Shows mean order value -->
                <div class="stat-card average slide-in-up" style="animation-delay: 0.5s;">
                    <h3>Avg Order</h3>
                    <!-- Display formatted average order value -->
                    <!-- Helps understand customer spending patterns -->
                    <!-- Calculated from completed orders only for accuracy -->
                    <div class="stat-value">₹<?php echo number_format($stats['avg_order_value'], 0); ?></div>
                    <small>Average order value</small>
                </div>
            </div>

            <!-- Orders Table -->
            <div class="orders-table-card slide-in-up" style="animation-delay: 0.6s;">
                <div class="orders-table-header">
                    <h3>All Orders</h3>
                </div>

                <?php 
                // ===================================================================
                // CONDITIONAL DISPLAY: Handle Empty Orders State
                // ===================================================================
                // Check if orders array is empty and display appropriate content
                if (empty($orders)): ?>
                    <!-- EMPTY STATE: Display when no orders exist -->
                    <div class="no-orders">
                        <h3>No Orders Found</h3>
                        <p>No orders have been placed yet.</p>
                    </div>
                <?php else: ?>
                    <!-- ===================================================================
                         ORDERS TABLE: Display all orders in tabular format
                         ===================================================================
                         This section creates a comprehensive table showing all order details
                         with proper formatting, security measures, and action buttons -->
                    <div class="table-wrapper">
                        <table class="orders-table">
                            <!-- TABLE HEADER: Define column structure -->
                            <thead>
                                <tr>
                                    <th>Order ID</th>      <!-- Unique order identifier -->
                                    <th>Customer &amp; Deliver To</th> <!-- Customer + shipping address -->
                                    <th>Items</th>         <!-- Products in the order -->
                                    <th>Amount</th>        <!-- Total monetary value -->
                                    <th>Status</th>        <!-- Current order status -->
                                    <th>Date</th>          <!-- When order was placed -->
                                    <th>Actions</th>       <!-- Admin action buttons -->
                                </tr>
                            </thead>
                            <tbody>
                                <?php 
                                // foreach loop iterates through array
                                foreach ($orders as $order): ?>
                                    <tr>
                                        <td>
                                            <!-- String concatenation with . operator -->
                                            <span class="order-id">#<?php echo $order['id']; ?></span>
                                        </td>
                                        
                                        <td>
                                            <span class="customer-name"><?php echo htmlspecialchars($order['recipient_name'] ?: $order['buyer_name']); ?></span>
                                            <?php if (!empty($order['delivery_address'])): ?>
                                                <div style="font-size: 0.8rem; color: #475569; max-width: 220px; margin-top: 0.2rem;">
                                                    <i class="fas fa-map-marker-alt text-primary"></i>
                                                    <?php echo htmlspecialchars($order['delivery_address']); ?>
                                                </div>
                                            <?php else: ?>
                                                <div style="font-size: 0.78rem; color: #b45309; margin-top: 0.2rem;">
                                                    No address
                                                </div>
                                            <?php endif; ?>
                                            <?php if (!empty($order['delivery_phone'])): ?>
                                                <div style="font-size: 0.76rem; color: #64748b;">
                                                    <i class="fas fa-phone"></i> <?php echo htmlspecialchars($order['delivery_phone']); ?>
                                                </div>
                                            <?php endif; ?>
                                        </td>
                                        
                                        <!-- ITEMS COLUMN: Display order items preview -->
                                        <td>
                                            <!-- Display items string from GROUP_CONCAT query -->
                                            <!-- Null coalescing operator (??) provides fallback if items is null -->
                                            <div class="items-preview"><?php echo htmlspecialchars($order['items'] ?? 'No items'); ?></div>
                                            <!-- Display total item count with visual badge -->
                                            <span class="item-count"><?php echo $order['item_count']; ?> items</span>
                                        </td>
                                        
                                        <!-- AMOUNT COLUMN: Display formatted monetary value -->
                                        <td>
                                            <!-- number_format() function with 2 decimal places -->
                                            <span class="amount">₹<?php echo number_format($order['total_amount'], 2); ?></span>
                                        </td>
                                        
                                        <td>
                                            <!-- ucfirst() capitalizes first letter -->
                                            <!-- ?? '' because orders.status is a nullable column; ucfirst(NULL) prints a "Deprecated" notice -->
                                            <span class="status-badge <?php echo htmlspecialchars($order['status'] ?? ''); ?>">
                                                <?php echo ucfirst($order['status'] ?? ''); ?>
                                            </span>
                                        </td>
                                        
                                        <td>
                                            <!-- strtotime() converts string to timestamp, date() formats output -->
                                            <div class="order-date"><?php echo date('M j, Y', strtotime($order['created_at'])); ?></div>
                                            <div class="order-date"><?php echo date('g:i A', strtotime($order['created_at'])); ?></div>
                                        </td>
                                        
                                        <!-- ACTIONS COLUMN: Admin action buttons -->
                                        <td>
                                            <div class="action-buttons">
                                                <!-- VIEW BUTTON: Link to detailed order view -->
                                                <a href="order-details.php?id=<?php echo $order['id']; ?>" class="btn btn-view">
                                                    👁️ View
                                                </a>
                                                
                                                <!-- EDIT BUTTON: Link to order editing interface -->
                                                <a href="edit-order.php?id=<?php echo $order['id']; ?>" class="btn btn-edit">
                                                    ✏️ Edit
                                                </a>
                                                
                                                <!-- DELETE BUTTON: Link to order deletion with confirmation -->
                                                <a href="delete-order.php?id=<?php echo $order['id']; ?>" 
                                                   class="btn btn-delete" 
                                                   onclick="return confirm('Are you sure you want to delete this order?')">
                                                    🗑️ Delete
                                                </a>
                                                <!-- onclick confirmation prevents accidental deletions -->
                                                <!-- JavaScript confirm() shows browser confirmation dialog -->
                                                <!-- return false cancels the link if user clicks "Cancel" -->
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </main>
    </div>
</body>
</html>