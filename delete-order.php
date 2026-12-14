<?php
session_start();
require_once 'config/database.php';
require_once 'includes/csrf.php';
require_once 'includes/orders.php';   // order_restock()
require_once 'includes/activity.php'; // activity_log()

// Check if user is logged in and is an admin
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header('Location: login.php');
    exit();
}

$order_id = isset($_GET['id']) ? intval($_GET['id']) : 0;

if ($order_id <= 0) {
    header('Location: admin-orders.php');
    exit();
}

// Handle deletion
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['confirm_delete']) && !csrf_valid()) {
    $error_message = 'Your session expired. Please press Delete Order again.';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['confirm_delete'])) {
    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("SELECT o.status, o.total_amount, u.username FROM orders o
                               LEFT JOIN users u ON u.id = o.user_id WHERE o.id = ? FOR UPDATE");
        $stmt->execute([$order_id]);
        $doomed = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$doomed) {
            $pdo->rollBack();
            header('Location: admin-orders.php');
            exit();
        }

        // Not shipped yet: the items are still on the shelf, so they go back into stock.
        // Shipped or delivered items have left, and cancelled orders already gave their stock back.
        $restocked = in_array($doomed['status'], ['pending', 'processing'], true);
        if ($restocked) {
            order_restock($pdo, $order_id);
        }
        activity_log($pdo, 'order.delete', 'order', $order_id,
            'Order of ' . ($doomed['username'] ?? 'deleted user') . ', ₹' . number_format((float) $doomed['total_amount'], 2)
            . ' (' . order_status_info($doomed['status'] ?: 'pending')['badge'] . ')' . ($restocked ? ' · items put back in stock' : ''));

        // Delete order items first (foreign key constraint)
        $stmt = $pdo->prepare("DELETE FROM order_items WHERE order_id = ?");
        $stmt->execute([$order_id]);
        
        // Delete the order
        $stmt = $pdo->prepare("DELETE FROM orders WHERE id = ?");
        $stmt->execute([$order_id]);
        
        $pdo->commit();
        header('Location: admin-orders.php?success=' . urlencode("Order #$order_id has been deleted." . ($restocked ? ' Its items went back into stock.' : '')));
        exit();

    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('delete-order: ' . $e->getMessage());
        $error_message = "The order could not be deleted. Please try again.";
    }
}

// Get order details for confirmation
try {
    $stmt = $pdo->prepare("
        SELECT o.*, u.username as buyer_name 
        FROM orders o 
        JOIN users u ON o.user_id = u.id 
        WHERE o.id = ?
    ");
    $stmt->execute([$order_id]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$order) {
        header('Location: admin-orders.php');
        exit();
    }
    
    // Get order items count
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM order_items WHERE order_id = ?");
    $stmt->execute([$order_id]);
    $items_count = $stmt->fetchColumn();
    
} catch (PDOException $e) {
    header('Location: admin-orders.php');
    exit();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Delete Order #<?php echo $order_id; ?> - Inventory Management</title>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <link rel="stylesheet" href="css/ecommerce-theme.css?v=1">
    <style>
        body {
            background: var(--ec-bg, #f8fafc);
            color: var(--ec-text, #0f172a);
            font-family: var(--ec-font, 'Inter', sans-serif);
            margin: 0;
            min-height: 100vh;
        }
        .delete-container {
            max-width: 560px;
            margin: 2.5rem auto;
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 16px;
            padding: 2rem;
            box-shadow: 0 4px 16px rgba(15, 23, 42, 0.06);
        }
        .delete-header { text-align: center; margin-bottom: 1.5rem; }
        .delete-icon {
            width: 60px;
            height: 60px;
            margin: 0 auto 0.9rem;
            border-radius: 50%;
            background: #fef2f2;
            color: #dc2626;
            border: 1px solid #fecaca;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.5rem;
        }
        .delete-title { margin: 0 0 0.35rem; font-size: 1.45rem; font-weight: 700; color: #0f172a; }
        .delete-subtitle { margin: 0; color: #64748b; font-size: 0.95rem; }
        .order-details {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 1rem 1.25rem;
            margin-bottom: 1.25rem;
        }
        .detail-row {
            display: flex;
            justify-content: space-between;
            padding: 0.45rem 0;
            border-bottom: 1px solid #e2e8f0;
            font-size: 0.92rem;
        }
        .detail-row:last-child { border-bottom: none; }
        .detail-label { color: #64748b; font-weight: 600; }
        .detail-value { color: #0f172a; font-weight: 600; }
        .warning-message {
            background: #fef2f2;
            border: 1px solid #fecaca;
            color: #991b1b;
            padding: 0.9rem 1rem;
            border-radius: 10px;
            font-size: 0.88rem;
            margin-bottom: 1.5rem;
        }
        .alert-error {
            background: #fef2f2;
            border: 1px solid #fecaca;
            color: #991b1b;
            padding: 0.9rem 1rem;
            border-radius: 10px;
            margin-bottom: 1.25rem;
        }
        .form-actions {
            display: flex;
            justify-content: flex-end;
            gap: 0.75rem;
        }
        .btn {
            display: inline-flex;
            align-items: center;
            gap: 0.45rem;
            padding: 0.65rem 1.25rem;
            border-radius: 10px;
            font-weight: 600;
            font-size: 0.92rem;
            text-decoration: none;
            border: 1px solid transparent;
            cursor: pointer;
        }
        .btn-secondary { background: #f1f5f9; color: #334155; border-color: #cbd5e1; }
        .btn-secondary:hover { background: #e2e8f0; }
        .btn-danger { background: #dc2626; color: #ffffff; }
        .btn-danger:hover { background: #b91c1c; }
    </style>
</head>
<body>
    <?php include 'includes/navbar.php'; ?>
    <div class="delete-container">
        <?php if (isset($error_message)): ?>
            <div class="alert alert-error">
                <i class="fas fa-exclamation-triangle"></i>
                <?php echo htmlspecialchars($error_message); ?>
            </div>
        <?php endif; ?>

        <div class="delete-header">
            <div class="delete-icon">
                <i class="fas fa-trash-alt"></i>
            </div>
            <h1 class="delete-title">Delete Order</h1>
            <p class="delete-subtitle">Are you sure you want to delete this order?</p>
        </div>

        <div class="order-details">
            <div class="detail-row">
                <span class="detail-label">Order ID:</span>
                <span class="detail-value">#<?php echo $order_id; ?></span>
            </div>
            <div class="detail-row">
                <span class="detail-label">Customer:</span>
                <span class="detail-value"><?php echo htmlspecialchars($order['buyer_name']); ?></span>
            </div>
            <div class="detail-row">
                <span class="detail-label">Total Amount:</span>
                <span class="detail-value">₹<?php echo number_format($order['total_amount'], 2); ?></span>
            </div>
            <div class="detail-row">
                <span class="detail-label">Status:</span>
                <!-- ?? '' because orders.status is a nullable column; ucfirst(NULL) prints a "Deprecated" notice -->
                <span class="detail-value"><?php echo ucfirst($order['status'] ?? ''); ?></span>
            </div>
            <div class="detail-row">
                <span class="detail-label">Items Count:</span>
                <span class="detail-value"><?php echo $items_count; ?> items</span>
            </div>
            <div class="detail-row">
                <span class="detail-label">Order Date:</span>
                <span class="detail-value"><?php echo date('F j, Y g:i A', strtotime($order['created_at'])); ?></span>
            </div>
        </div>

        <div class="warning-message">
            <i class="fas fa-exclamation-triangle"></i>
            <strong>Warning:</strong> This action cannot be undone. All order data and associated items will be permanently deleted.
            <?php if (in_array($order['status'], ['pending', 'processing'], true)): ?>
                The items haven't shipped yet, so they will go back into stock.
            <?php endif; ?>
        </div>

        <form method="POST" action="delete-order.php?id=<?php echo (int) $order_id; ?>">
            <?php echo csrf_field(); ?>
            <div class="form-actions">
                <a href="admin-orders.php" class="btn btn-secondary">
                    <i class="fas fa-times"></i> Cancel
                </a>
                <button type="submit" name="confirm_delete" class="btn btn-danger">
                    <i class="fas fa-trash"></i> Delete Order
                </button>
            </div>
        </form>
    </div>
</body>
</html>