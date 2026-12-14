<?php
session_start();
require_once 'config/database.php';
require_once 'includes/address-helpers.php';
require_once 'includes/csrf.php';

// Check if user is logged in and is a supplier
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'supplier') {
    header('Location: login.php');
    exit();
}

$user_id = (int) $_SESSION['user_id'];
$errors = [];

try {
    $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    $profile = getSupplierProfile($pdo, $user_id);

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM products WHERE supplier_id = ? AND COALESCE(is_deleted, 0) = 0");
    $stmt->execute([$user_id]);
    $total_products = (int) $stmt->fetchColumn();

    $stmt = $pdo->prepare("
        SELECT COUNT(DISTINCT o.id)
        FROM orders o
        JOIN order_items oi ON o.id = oi.order_id
        JOIN products p ON oi.product_id = p.id
        WHERE p.supplier_id = ?
    ");
    $stmt->execute([$user_id]);
    $total_orders = (int) $stmt->fetchColumn();

    $stmt = $pdo->prepare("
        SELECT COALESCE(SUM(oi.price * oi.quantity), 0)
        FROM order_items oi
        JOIN products p ON oi.product_id = p.id
        WHERE p.supplier_id = ?
    ");
    $stmt->execute([$user_id]);
    $total_revenue = (float) ($stmt->fetchColumn() ?: 0);
} catch (PDOException $e) {
    $user = null;
    $profile = ['company_name' => '', 'address' => '', 'phone' => ''];
    $total_products = 0;
    $total_orders = 0;
    $total_revenue = 0;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Security: only save when the form came from this page (CSRF token)
    if (!csrf_valid()) {
        $errors[] = 'Your session expired. Please check your details and press Save again.';
    }
    $full_name = trim($_POST['name'] ?? '');
    $username = trim($_POST['username'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $company_name = trim($_POST['company_name'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $address = trim($_POST['address'] ?? '');
    $current_password = $_POST['current_password'] ?? '';
    $new_password = $_POST['new_password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';

    if (empty($full_name) || empty($username) || empty($email)) {
        $errors[] = 'Contact name, username, and email are required';
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Please enter a valid email address';
    }
    if (empty($company_name)) {
        $errors[] = 'Store / Company name is required';
    }
    if (empty($phone)) {
        $errors[] = 'Business phone number is required';
    }
    if (empty($address)) {
        $errors[] = 'Warehouse / Dispatch address is required';
    }

    if (empty($errors)) {
        try {
            $stmt = $pdo->prepare("SELECT id FROM users WHERE (username = ? OR email = ?) AND id != ?");
            $stmt->execute([$username, $email, $user_id]);
            if ($stmt->rowCount() > 0) {
                $errors[] = 'Username or email already exists';
            }
        } catch (PDOException $e) {
            $errors[] = 'Database error occurred';
        }
    }

    $update_password = false;
    if (!empty($new_password)) {
        if (empty($current_password)) {
            $errors[] = 'Current password is required to change password';
        } elseif (!password_verify($current_password, $user['password'])) {
            $errors[] = 'Current password is incorrect';
        } elseif ($new_password !== $confirm_password) {
            $errors[] = 'New passwords do not match';
        } elseif (strlen($new_password) < 6) {
            $errors[] = 'New password must be at least 6 characters';
        } else {
            $update_password = true;
        }
    }

    if (empty($errors)) {
        try {
            $pdo->beginTransaction();
            if ($update_password) {
                $hashed_password = password_hash($new_password, PASSWORD_DEFAULT);
                $stmt = $pdo->prepare("UPDATE users SET name = ?, username = ?, email = ?, password = ? WHERE id = ?");
                $stmt->execute([$full_name, $username, $email, $hashed_password, $user_id]);
            } else {
                $stmt = $pdo->prepare("UPDATE users SET name = ?, username = ?, email = ? WHERE id = ?");
                $stmt->execute([$full_name, $username, $email, $user_id]);
            }

            saveSupplierProfile($pdo, $user_id, $company_name, $address, $phone);
            $pdo->commit();

            $_SESSION['username'] = $username;
            $success_message = 'Store profile and warehouse address updated successfully!';

            $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
            $stmt->execute([$user_id]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
            $profile = getSupplierProfile($pdo, $user_id);
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errors[] = 'Failed to update store profile';
        }
    } else {
        $user['name'] = $full_name;
        $user['username'] = $username;
        $user['email'] = $email;
        $profile['company_name'] = $company_name;
        $profile['phone'] = $phone;
        $profile['address'] = $address;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Store Profile &amp; Warehouse Address - ProStock</title>
    <link rel="stylesheet" href="css/base.css?v=4">
    <link rel="stylesheet" href="css/unified-dashboard.css?v=4">
    <style>
        .profile-grid {
            display: grid;
            grid-template-columns: 1fr 2fr;
            gap: 1.5rem;
            align-items: start;
        }
        .profile-card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 16px;
            padding: 1.75rem;
            box-shadow: 0 1px 3px rgba(15, 23, 42, 0.06);
        }
        .stat-row {
            display: flex;
            justify-content: space-between;
            padding: 0.85rem 0;
            border-bottom: 1px solid #f1f5f9;
        }
        .stat-row:last-child { border-bottom: none; }
        .address-banner {
            background: #fffbeb;
            border: 1px solid #fde68a;
            color: #92400e;
            padding: 0.9rem 1.1rem;
            border-radius: 10px;
            margin-bottom: 1rem;
            font-size: 0.92rem;
        }
        .saved-address-box {
            background: #eff6ff;
            border: 1px solid #bfdbfe;
            color: #1e40af;
            border-radius: 12px;
            padding: 1rem 1.15rem;
            margin-top: 1.25rem;
            font-size: 0.9rem;
        }
        @media (max-width: 900px) {
            .profile-grid { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>
    <?php include 'includes/navbar.php'; ?>
    <div class="container">
        <main>
            <h2><i class="fas fa-store text-primary"></i> Store Profile &amp; Warehouse Address</h2>

            <div class="profile-grid">
                <div class="profile-card">
                    <h3>Store Summary</h3>
                    <div style="margin-top: 0.75rem;">
                        <div class="stat-row">
                            <strong>Active Products</strong>
                            <span style="color: #2563eb; font-weight: 700;"><?php echo $total_products; ?></span>
                        </div>
                        <div class="stat-row">
                            <strong>Orders Received</strong>
                            <span style="color: #0284c7; font-weight: 700;"><?php echo $total_orders; ?></span>
                        </div>
                        <div class="stat-row">
                            <strong>Total Revenue</strong>
                            <span style="color: #059669; font-weight: 700;">₹<?php echo number_format($total_revenue, 2); ?></span>
                        </div>
                        <div class="stat-row">
                            <strong>Member Since</strong>
                            <span style="color: #64748b;"><?php echo !empty($user['created_at']) ? date('M Y', strtotime($user['created_at'])) : 'N/A'; ?></span>
                        </div>
                    </div>

                    <?php if (!empty($profile['address'])): ?>
                        <div class="saved-address-box">
                            <strong><i class="fas fa-warehouse"></i> Dispatch / Store Address</strong>
                            <p style="margin: 0.45rem 0 0.25rem; font-weight: 700; color: #0f172a;">
                                <?php echo htmlspecialchars($profile['company_name'] ?: ($user['username'] ?? 'Store')); ?>
                            </p>
                            <p style="margin: 0 0 0.25rem; color: #334155; line-height: 1.45;">
                                <?php echo nl2br(htmlspecialchars($profile['address'])); ?>
                            </p>
                            <?php if (!empty($profile['phone'])): ?>
                                <small><i class="fas fa-phone"></i> <?php echo htmlspecialchars($profile['phone']); ?></small>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="profile-card">
                    <h3>Business &amp; Dispatch Details</h3>

                    <?php if (empty($profile['address']) || empty($profile['phone']) || empty($profile['company_name'])): ?>
                        <div class="address-banner">
                            <i class="fas fa-exclamation-triangle"></i>
                            <strong>Store address incomplete:</strong> Add your company name, phone, and warehouse/dispatch address so buyers and admins know where orders ship from.
                        </div>
                    <?php endif; ?>

                    <?php if (isset($success_message)): ?>
                        <div class="alert alert-success">
                            <i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($success_message); ?>
                        </div>
                    <?php endif; ?>

                    <?php if (!empty($errors)): ?>
                        <div class="alert alert-error">
                            <?php foreach ($errors as $error): ?>
                                <p style="margin: 0.2rem 0;"><?php echo htmlspecialchars($error); ?></p>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <form method="POST" style="margin-top: 1rem;">
                        <?php echo csrf_field(); ?>
                        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 1rem;">
                            <div class="form-group">
                                <label for="company_name">Store / Company Name:</label>
                                <input type="text" id="company_name" name="company_name" value="<?php echo htmlspecialchars($profile['company_name']); ?>" placeholder="e.g. TechHub Electronics" required>
                            </div>
                            <div class="form-group">
                                <label for="name">Contact Person Name:</label>
                                <input type="text" id="name" name="name" value="<?php echo htmlspecialchars($user['name'] ?? $user['username'] ?? ''); ?>" required>
                            </div>
                        </div>

                        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 1rem;">
                            <div class="form-group">
                                <label for="username">Username:</label>
                                <input type="text" id="username" name="username" value="<?php echo htmlspecialchars($user['username'] ?? ''); ?>" required>
                            </div>
                            <div class="form-group">
                                <label for="email">Business Email:</label>
                                <input type="email" id="email" name="email" value="<?php echo htmlspecialchars($user['email'] ?? ''); ?>" required>
                            </div>
                        </div>

                        <div class="form-group">
                            <label for="phone">Business Phone Number:</label>
                            <input type="text" id="phone" name="phone" value="<?php echo htmlspecialchars($profile['phone']); ?>" placeholder="e.g. +91 98765 00001" required>
                        </div>

                        <div class="form-group">
                            <label for="address">Warehouse / Dispatch Address:</label>
                            <textarea id="address" name="address" rows="3" placeholder="Shop/Warehouse No., Building, Street, City, State, PIN Code" required><?php echo htmlspecialchars($profile['address']); ?></textarea>
                        </div>

                        <hr style="margin: 1.75rem 0; border-color: #e2e8f0;">
                        <h4 style="margin-bottom: 1rem;">Change Password (Optional)</h4>

                        <div class="form-group">
                            <label for="current_password">Current Password:</label>
                            <input type="password" id="current_password" name="current_password">
                        </div>

                        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 1rem;">
                            <div class="form-group">
                                <label for="new_password">New Password:</label>
                                <input type="password" id="new_password" name="new_password">
                            </div>
                            <div class="form-group">
                                <label for="confirm_password">Confirm New Password:</label>
                                <input type="password" id="confirm_password" name="confirm_password">
                            </div>
                        </div>

                        <div style="margin-top: 1.5rem; display: flex; gap: 0.75rem; flex-wrap: wrap;">
                            <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> Save Store Profile</button>
                            <a href="supplier-dashboard.php" class="btn btn-secondary">Back to Dashboard</a>
                        </div>
                    </form>
                </div>
            </div>
        </main>
    </div>
</body>
</html>
