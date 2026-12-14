<?php
session_start();
require_once 'config/database.php';
require_once 'includes/address-helpers.php';
require_once 'includes/orders.php'; // shared status + stock rules
require_once 'includes/activity.php'; // activity_log()
require_once 'includes/csrf.php';
ensureOrderShippingColumns($pdo);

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

// Only these five values exist in the orders.status ENUM column.
// Any other value would be saved as an empty status (non-strict MySQL) or cause a database error (strict MySQL)
$allowed_statuses = ['pending', 'processing', 'shipped', 'completed', 'cancelled'];

// Reject an unknown status before touching the database (strict in_array = exact text match only)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !csrf_valid()) {
    // The form carries a CSRF token, so another website can't submit it for a signed-in admin
    $error_message = "Your session expired. Please check the changes and press Save again.";
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && !in_array($_POST['status'] ?? '', $allowed_statuses, true)) {
    $error_message = "Invalid order status. Please choose Pending, Processing, Shipped, Completed or Cancelled.";
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Handle form submission (the status was checked above)
    try {
        $pdo->beginTransaction();

        // Lock the order so nobody else changes it (or its stock) while we save
        $stmt = $pdo->prepare('SELECT status FROM orders WHERE id = ? FOR UPDATE');
        $stmt->execute([$order_id]);
        $old_status = (string) $stmt->fetchColumn();
        // A cancelled order's items are already back in stock, so quantity edits don't touch stock
        $order_holds_stock = ($old_status !== 'cancelled');

        $status = $_POST['status'];
        $total_amount = floatval($_POST['total_amount']);
        $shipping_name = trim($_POST['shipping_name'] ?? '');
        $shipping_phone = trim($_POST['shipping_phone'] ?? '');
        $shipping_address = trim($_POST['shipping_address'] ?? '');
        $delivery_notes = trim($_POST['delivery_notes'] ?? '');

        // Update order items. Stock follows the change: more items are taken out of stock
        // (refused if there isn't enough), fewer / removed items go back into stock.
        if (isset($_POST['items']) && is_array($_POST['items'])) {
            $find = $pdo->prepare('SELECT oi.quantity, oi.product_id, p.name FROM order_items oi JOIN products p ON p.id = oi.product_id WHERE oi.id = ? AND oi.order_id = ?');
            $take = $pdo->prepare('UPDATE products SET stock_quantity = stock_quantity - ? WHERE id = ? AND stock_quantity >= ?');
            $give = $pdo->prepare('UPDATE products SET stock_quantity = COALESCE(stock_quantity, 0) + ? WHERE id = ?');
            foreach ($_POST['items'] as $item_id => $item_data) {
                if (!is_array($item_data)) {
                    continue;
                }
                $quantity = intval($item_data['quantity'] ?? 0);
                $price = floatval($item_data['price'] ?? 0);

                $find->execute([(int) $item_id, $order_id]);
                $current = $find->fetch(PDO::FETCH_ASSOC);
                if (!$current) {
                    continue; // not an item of this order
                }
                $new_qty = max(0, $quantity);
                $delta = $new_qty - (int) $current['quantity'];
                if ($order_holds_stock && $delta > 0) {
                    $take->execute([$delta, $current['product_id'], $delta]);
                    if ($take->rowCount() !== 1) {
                        throw new RuntimeException('Not enough stock to add ' . $delta . ' more of ' . $current['name'] . '.');
                    }
                } elseif ($order_holds_stock && $delta < 0) {
                    $give->execute([-$delta, $current['product_id']]);
                }

                if ($new_qty > 0) {
                    $stmt = $pdo->prepare("UPDATE order_items SET quantity = ?, price = ? WHERE id = ? AND order_id = ?");
                    $stmt->execute([$new_qty, $price, (int) $item_id, $order_id]);
                } else {
                    // Remove item if quantity is 0
                    $stmt = $pdo->prepare("DELETE FROM order_items WHERE id = ? AND order_id = ?");
                    $stmt->execute([(int) $item_id, $order_id]);
                }
            }
        }

        $stmt = $pdo->prepare("UPDATE orders SET total_amount = ?, shipping_name = ?, shipping_phone = ?, shipping_address = ?, delivery_notes = ? WHERE id = ?");
        $stmt->execute([$total_amount, $shipping_name, $shipping_phone, $shipping_address, $delivery_notes, $order_id]);

        // Status last, through the shared rules (cancel = items back into stock, re-open = taken out again)
        [$status_ok, $status_message] = order_change_status($pdo, $order_id, $status, (int) $_SESSION['user_id'], 'Edited by admin');
        if (!$status_ok) {
            throw new RuntimeException($status_message);
        }

        activity_log($pdo, 'order.edit', 'order', $order_id,
            'Total ₹' . number_format((float) $total_amount, 2) . ' · status ' . order_status_info($status)['badge']);
        $pdo->commit();
        if ($old_status !== $status) { require_once 'includes/mailer.php'; mailer_send_order_status($pdo, $order_id, $status, 'admin'); } // status email to the buyer, sent after the page is done
        $_SESSION['success_message'] = "Order updated successfully!";
        // order-details.php shows ?success=... messages, so the admin sees that the save worked
        header('Location: order-details.php?id=' . $order_id . '&success=' . urlencode('Order updated successfully!'));
        exit();

    } catch (RuntimeException $e) {
        // A rule said no (for example not enough stock): nothing was saved
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error_message = $e->getMessage() . ' Nothing was changed.';
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('edit-order: ' . $e->getMessage());
        $error_message = "The order could not be saved. Nothing was changed.";
    }
}

// Get order details
try {
    $stmt = $pdo->prepare("
        SELECT o.*, u.username as buyer_name, u.name as buyer_full_name, u.email as buyer_email,
               bp.address as profile_address, bp.phone as profile_phone
        FROM orders o 
        JOIN users u ON o.user_id = u.id 
        LEFT JOIN buyer_profile bp ON u.id = bp.user_id
        WHERE o.id = ?
    ");
    $stmt->execute([$order_id]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$order) {
        header('Location: admin-orders.php');
        exit();
    }
    
    // Get order items
    $stmt = $pdo->prepare("
        SELECT oi.*, p.name, p.image, u.username as supplier_name 
        FROM order_items oi 
        JOIN products p ON oi.product_id = p.id 
        JOIN users u ON p.supplier_id = u.id 
        WHERE oi.order_id = ?
    ");
    $stmt->execute([$order_id]);
    $order_items = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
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
    <title>Edit Order #<?php echo $order_id; ?> - Inventory Management</title>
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
        .container {
            max-width: 1080px;
            margin: 0 auto;
            padding: 1.5rem 1.25rem 3rem;
        }
        .header {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 14px;
            padding: 1.25rem 1.75rem;
            margin-bottom: 1.5rem;
            box-shadow: 0 1px 3px rgba(15, 23, 42, 0.05);
        }
        .header-content {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 1rem;
        }
        .header h1 { margin: 0; font-size: 1.45rem; font-weight: 700; color: #0f172a; }
        .back-btn {
            display: inline-flex;
            align-items: center;
            gap: 0.45rem;
            padding: 0.55rem 1rem;
            background: #f1f5f9;
            color: #334155;
            border: 1px solid #cbd5e1;
            border-radius: 10px;
            text-decoration: none;
            font-weight: 600;
            font-size: 0.88rem;
        }
        .back-btn:hover { background: #e2e8f0; }
        .form-container {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 14px;
            padding: 1.75rem;
            box-shadow: 0 1px 3px rgba(15, 23, 42, 0.05);
        }
        .order-info {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
            gap: 1rem;
            margin-bottom: 1.5rem;
        }
        .info-card {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 1.1rem 1.25rem;
        }
        .info-card h3 { margin: 0 0 0.8rem; font-size: 1rem; font-weight: 700; color: #0f172a; }
        .info-row {
            display: flex;
            justify-content: space-between;
            padding: 0.4rem 0;
            border-bottom: 1px solid #e2e8f0;
            font-size: 0.9rem;
        }
        .info-row:last-child { border-bottom: none; }
        .info-label { color: #64748b; font-weight: 600; }
        .info-value { color: #0f172a; font-weight: 600; }
        .status-badge {
            padding: 0.2rem 0.65rem;
            border-radius: 999px;
            font-size: 0.78rem;
            font-weight: 700;
        }
        .status-pending { background: #fef3c7; color: #92400e; }
        .status-processing { background: #e0f2fe; color: #075985; }
        .status-shipped { background: #ede9fe; color: #5b21b6; }
        .status-completed { background: #d1fae5; color: #065f46; }
        .status-cancelled { background: #fee2e2; color: #991b1b; }
        .form-group { margin-bottom: 1.15rem; }
        .form-group label {
            display: block;
            margin-bottom: 0.4rem;
            font-weight: 600;
            font-size: 0.9rem;
            color: #0f172a;
        }
        .form-control, .table-input {
            width: 100%;
            padding: 0.65rem 0.85rem;
            border: 1px solid #cbd5e1;
            border-radius: 10px;
            background: #ffffff;
            color: #0f172a;
            font-size: 0.95rem;
            box-sizing: border-box;
        }
        .table-input { width: 96px; padding: 0.45rem 0.6rem; }
        .form-control:focus, .table-input:focus {
            outline: none;
            border-color: #2563eb;
            box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.14);
        }
        .items-section { margin-top: 1.5rem; }
        .items-section h3 { font-size: 1.1rem; font-weight: 700; color: #0f172a; margin-bottom: 0.85rem; }
        .items-table { width: 100%; border-collapse: collapse; }
        .items-table th {
            background: #f8fafc;
            color: #475569;
            font-size: 0.8rem;
            text-transform: uppercase;
            padding: 0.75rem 0.85rem;
            text-align: left;
            border-bottom: 1px solid #e2e8f0;
        }
        .items-table td {
            padding: 0.8rem 0.85rem;
            border-bottom: 1px solid #f1f5f9;
            vertical-align: middle;
        }
        .product-display { display: flex; align-items: center; gap: 0.75rem; }
        .product-image, .product-placeholder {
            width: 44px;
            height: 44px;
            border-radius: 8px;
            object-fit: cover;
            border: 1px solid #e2e8f0;
            flex-shrink: 0;
        }
        .product-placeholder {
            display: flex;
            align-items: center;
            justify-content: center;
            background: #f1f5f9;
            color: #94a3b8;
        }
        .product-name { font-weight: 600; color: #0f172a; }
        .subtotal { color: #059669; }
        .alert-error {
            background: #fef2f2;
            border: 1px solid #fecaca;
            color: #991b1b;
            padding: 0.9rem 1.1rem;
            border-radius: 10px;
            margin-bottom: 1.25rem;
        }
        .form-actions {
            display: flex;
            justify-content: flex-end;
            gap: 0.75rem;
            margin-top: 1.5rem;
            padding-top: 1.25rem;
            border-top: 1px solid #e2e8f0;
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
        .btn-primary { background: #2563eb; color: #ffffff; }
        .btn-primary:hover { background: #1d4ed8; }
        .btn-secondary { background: #f1f5f9; color: #334155; border-color: #cbd5e1; }
        .btn-secondary:hover { background: #e2e8f0; }
    </style>
</head>
<body>
    <?php include 'includes/navbar.php'; ?>
    <div class="container">
        <!-- Header -->
        <div class="header fade-in-up">
            <div class="header-content">
                <h1><i class="fas fa-edit"></i> Edit Order #<?php echo $order_id; ?></h1>
                <a href="order-details.php?id=<?php echo $order_id; ?>" class="back-btn">
                    <i class="fas fa-arrow-left"></i> Back to Order Details
                </a>
            </div>
        </div>

        <!-- Form Container -->
        <div class="form-container fade-in-up">
            <?php if (isset($error_message)): ?>
                <div class="alert alert-error">
                    <i class="fas fa-exclamation-triangle"></i>
                    <?php echo htmlspecialchars($error_message); ?>
                </div>
            <?php endif; ?>

            <form method="POST" action="">
                <?php echo csrf_field(); ?>
                <!-- Order Information -->
                <div class="order-info">
                    <div class="info-card">
                        <h3><i class="fas fa-info-circle"></i> Order Information</h3>
                        <div class="info-row">
                            <span class="info-label">Order ID:</span>
                            <span class="info-value">#<?php echo $order_id; ?></span>
                        </div>
                        <div class="info-row">
                            <span class="info-label">Order Date:</span>
                            <span class="info-value"><?php echo date('F j, Y g:i A', strtotime($order['created_at'])); ?></span>
                        </div>
                        <div class="info-row">
                            <span class="info-label">Current Status:</span>
                            <!-- ?? '' because orders.status is a nullable column; ucfirst(NULL) prints a "Deprecated" notice -->
                            <span class="status-badge status-<?php echo htmlspecialchars($order['status'] ?? ''); ?>">
                                <?php echo ucfirst($order['status'] ?? ''); ?>
                            </span>
                        </div>
                    </div>

                    <div class="info-card">
                        <h3><i class="fas fa-user"></i> Customer Information</h3>
                        <div class="info-row">
                            <span class="info-label">Name:</span>
                            <span class="info-value"><?php echo htmlspecialchars($order['buyer_name']); ?></span>
                        </div>
                        <div class="info-row">
                            <span class="info-label">Email:</span>
                            <!-- users.email can be NULL; ?? '' avoids a "Deprecated" notice from htmlspecialchars(NULL) -->
                            <span class="info-value"><?php echo htmlspecialchars($order['buyer_email'] ?? ''); ?></span>
                        </div>
                        <div class="info-row">
                            <span class="info-label">User ID:</span>
                            <span class="info-value">#<?php echo $order['user_id']; ?></span>
                        </div>
                    </div>
                </div>

                <!-- Order Status and Total -->
                <div class="form-group">
                    <label for="status"><i class="fas fa-flag"></i> Order Status</label>
                    <select name="status" id="status" class="form-control" required>
                        <option value="pending" <?php echo ($order['status'] === 'pending') ? 'selected' : ''; ?>>Pending</option>
                        <option value="processing" <?php echo ($order['status'] === 'processing') ? 'selected' : ''; ?>>Processing</option>
                        <option value="shipped" <?php echo ($order['status'] === 'shipped') ? 'selected' : ''; ?>>Shipped</option>
                        <option value="completed" <?php echo ($order['status'] === 'completed') ? 'selected' : ''; ?>>Completed</option>
                        <option value="cancelled" <?php echo ($order['status'] === 'cancelled') ? 'selected' : ''; ?>>Cancelled</option>
                    </select>
                </div>

                <div class="form-group">
                    <label for="total_amount"><i class="fas fa-dollar-sign"></i> Total Amount</label>
                    <input type="number" name="total_amount" id="total_amount" class="form-control" 
                           value="<?php echo $order['total_amount']; ?>" step="0.01" min="0" required>
                </div>

                <?php
                    $eo_ship_name = $order['shipping_name'] ?: ($order['buyer_full_name'] ?: $order['buyer_name']);
                    $eo_ship_phone = $order['shipping_phone'] ?: ($order['profile_phone'] ?? '');
                    $eo_ship_addr = $order['shipping_address'] ?: ($order['profile_address'] ?? '');
                    $eo_notes = $order['delivery_notes'] ?? '';
                ?>
                <div class="form-group">
                    <label for="shipping_name"><i class="fas fa-user"></i> Recipient Name</label>
                    <input type="text" name="shipping_name" id="shipping_name" class="form-control"
                           value="<?php echo htmlspecialchars($eo_ship_name); ?>">
                </div>

                <div class="form-group">
                    <label for="shipping_phone"><i class="fas fa-phone"></i> Delivery Phone</label>
                    <input type="text" name="shipping_phone" id="shipping_phone" class="form-control"
                           value="<?php echo htmlspecialchars($eo_ship_phone); ?>">
                </div>

                <div class="form-group">
                    <label for="shipping_address"><i class="fas fa-map-marker-alt"></i> Delivery Address</label>
                    <textarea name="shipping_address" id="shipping_address" rows="3" class="form-control"><?php echo htmlspecialchars($eo_ship_addr); ?></textarea>
                </div>

                <div class="form-group">
                    <label for="delivery_notes"><i class="fas fa-sticky-note"></i> Delivery Instructions</label>
                    <input type="text" name="delivery_notes" id="delivery_notes" class="form-control"
                           value="<?php echo htmlspecialchars($eo_notes); ?>">
                </div>

                <!-- Order Items -->
                <div class="items-section">
                    <h3><i class="fas fa-box"></i> Order Items</h3>
                    
                    <?php if (empty($order_items)): ?>
                        <div style="text-align: center; padding: 40px; color: #64748b;">
                            <i class="fas fa-box-open" style="font-size: 3rem; margin-bottom: 20px; opacity: 0.5;"></i>
                            <p>No items found in this order.</p>
                        </div>
                    <?php else: ?>
                        <table class="items-table">
                            <thead>
                                <tr>
                                    <th>Product</th>
                                    <th>Supplier</th>
                                    <th>Quantity</th>
                                    <th>Unit Price</th>
                                    <th>Subtotal</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php 
                                $total = 0;
                                foreach ($order_items as $item): 
                                    $subtotal = $item['price'] * $item['quantity'];
                                    $total += $subtotal;
                                ?>
                                    <tr>
                                        <td>
                                            <div class="product-display">
                                                <?php if ($item['image']): ?>
                                                    <img src="<?php echo htmlspecialchars($item['image']); ?>" 
                                                         alt="Product" class="product-image">
                                                <?php else: ?>
                                                    <div class="product-placeholder">
                                                        <i class="fas fa-box"></i>
                                                    </div>
                                                <?php endif; ?>
                                                <span class="product-name"><?php echo htmlspecialchars($item['name']); ?></span>
                                            </div>
                                        </td>
                                        <td><?php echo htmlspecialchars($item['supplier_name']); ?></td>
                                        <td>
                                            <input type="number" name="items[<?php echo $item['id']; ?>][quantity]" 
                                                   value="<?php echo $item['quantity']; ?>" 
                                                   min="0" class="table-input" 
                                                   onchange="updateSubtotal(this, <?php echo $item['price']; ?>)">
                                        </td>
                                        <td>
                                            ₹<input type="number" name="items[<?php echo $item['id']; ?>][price]"
                                                    value="<?php echo $item['price']; ?>" 
                                                    step="0.01" min="0" class="table-input"
                                                    onchange="updateSubtotal(this.parentNode.previousElementSibling.querySelector('input'), this.value)">
                                        </td>
                                        <td>
                                            <strong class="subtotal">₹<?php echo number_format($subtotal, 2); ?></strong>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </div>

                <!-- Form Actions -->
                <div class="form-actions">
                    <a href="order-details.php?id=<?php echo $order_id; ?>" class="btn btn-secondary">
                        <i class="fas fa-times"></i> Cancel
                    </a>
                    <button type="submit" class="btn btn-primary">
                        <i class="fas fa-save"></i> Update Order
                    </button>
                </div>
            </form>
        </div>
    </div>

    <script>
        function updateSubtotal(quantityInput, price) {
            const quantity = parseFloat(quantityInput.value) || 0;
            const unitPrice = parseFloat(price) || 0;
            const subtotal = quantity * unitPrice;
            
            const subtotalCell = quantityInput.closest('tr').querySelector('.subtotal');
            subtotalCell.textContent = '$' + subtotal.toFixed(2);
            
            // Update total amount
            updateTotalAmount();
        }
        
        function updateTotalAmount() {
            let total = 0;
            document.querySelectorAll('.subtotal').forEach(function(cell) {
                const amount = parseFloat(cell.textContent.replace('$', '')) || 0;
                total += amount;
            });
            
            document.getElementById('total_amount').value = total.toFixed(2);
        }
        
        // Add event listeners for real-time updates
        document.addEventListener('DOMContentLoaded', function() {
            const quantityInputs = document.querySelectorAll('input[name*="[quantity]"]');
            const priceInputs = document.querySelectorAll('input[name*="[price]"]');
            
            quantityInputs.forEach(function(input) {
                input.addEventListener('input', function() {
                    const priceInput = this.closest('tr').querySelector('input[name*="[price]"]');
                    updateSubtotal(this, priceInput.value);
                });
            });
            
            priceInputs.forEach(function(input) {
                input.addEventListener('input', function() {
                    const quantityInput = this.closest('tr').querySelector('input[name*="[quantity]"]');
                    updateSubtotal(quantityInput, this.value);
                });
            });
        });
    </script>
</body>
</html>