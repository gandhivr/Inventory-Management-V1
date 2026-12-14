<?php
session_start();
require_once 'config/database.php';
require_once 'includes/address-helpers.php';
require_once 'includes/csrf.php';

// Check if user is logged in and is a buyer
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'buyer') {
    header('Location: login.php');
    exit();
}

$user_id = (int) $_SESSION['user_id'];
$errors = [];

// Get user information and saved delivery profile
try {
    $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    $profile = getBuyerProfile($pdo, $user_id);

    // Get user statistics
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM orders WHERE user_id = ?");
    $stmt->execute([$user_id]);
    $total_orders = $stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT COALESCE(SUM(total_amount), 0) FROM orders WHERE user_id = ? AND status = 'completed'");
    $stmt->execute([$user_id]);
    $total_spent = $stmt->fetchColumn() ?: 0;

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM cart WHERE user_id = ?");
    $stmt->execute([$user_id]);
    $cart_items = $stmt->fetchColumn();

} catch (PDOException $e) {
    $user = null;
    $profile = ['address' => '', 'phone' => ''];
    $total_orders = 0;
    $total_spent = 0;
    $cart_items = 0;
}

// Handle profile and delivery address update
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Security: only save when the form came from this page (CSRF token)
    if (!csrf_valid()) {
        $errors[] = 'Your session expired. Please check your details and press Save again.';
    }
    $full_name = trim($_POST['name'] ?? '');
    $username = trim($_POST['username'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $address = trim($_POST['address'] ?? '');
    $current_password = $_POST['current_password'] ?? '';
    $new_password = $_POST['new_password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';

    if (empty($full_name) || empty($username) || empty($email)) {
        $errors[] = 'Full name, username, and email are required';
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Please enter a valid email address';
    }
    if (empty($phone)) {
        $errors[] = 'Contact phone number is required for deliveries';
    }
    if (empty($address)) {
        $errors[] = 'Delivery address is required so orders can be shipped to you';
    }

    // Check if username/email already exists (excluding current user)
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

    // Handle password change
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

            saveBuyerProfile($pdo, $user_id, $address, $phone);
            $pdo->commit();

            $_SESSION['username'] = $username;
            $success_message = 'Profile and delivery address updated successfully!';

            // Refresh user and profile data
            $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
            $stmt->execute([$user_id]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
            $profile = getBuyerProfile($pdo, $user_id);
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errors[] = 'Failed to update profile';
        }
    } else {
        // Keep entered values on validation error
        $user['name'] = $full_name;
        $user['username'] = $username;
        $user['email'] = $email;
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
    <title>My Profile &amp; Delivery Address - ProStock</title>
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
            background: #f0fdf4;
            border: 1px solid #bbf7d0;
            color: #166534;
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
            <h2><i class="fas fa-user-cog text-primary"></i> My Profile &amp; Delivery Address</h2>

            <div class="profile-grid">
                <!-- Profile Statistics + Current Saved Delivery Address -->
                <div class="profile-card">
                    <h3>Account Overview</h3>
                    <div style="margin-top: 0.75rem;">
                        <div class="stat-row">
                            <strong>Total Orders</strong>
                            <span style="color: #2563eb; font-weight: 700;"><?php echo $total_orders; ?></span>
                        </div>
                        <div class="stat-row">
                            <strong>Total Spent</strong>
                            <span style="color: #059669; font-weight: 700;">₹<?php echo number_format($total_spent, 2); ?></span>
                        </div>
                        <div class="stat-row">
                            <strong>Cart Items</strong>
                            <span style="color: #d97706; font-weight: 700;"><?php echo $cart_items; ?></span>
                        </div>
                        <div class="stat-row">
                            <strong>Member Since</strong>
                            <span style="color: #64748b;"><?php echo !empty($user['created_at']) ? date('M Y', strtotime($user['created_at'])) : 'N/A'; ?></span>
                        </div>
                    </div>

                    <?php if (!empty($profile['address'])): ?>
                        <div class="saved-address-box">
                            <strong><i class="fas fa-map-marker-alt"></i> Saved Delivery Address</strong>
                            <p style="margin: 0.45rem 0 0.25rem; color: #0f172a; line-height: 1.45;">
                                <?php echo nl2br(htmlspecialchars($profile['address'])); ?>
                            </p>
                            <?php if (!empty($profile['phone'])): ?>
                                <small><i class="fas fa-phone"></i> <?php echo htmlspecialchars($profile['phone']); ?></small>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Profile & Address Form -->
                <div class="profile-card">
                    <h3>Account &amp; Delivery Details</h3>

                    <?php if (empty($profile['address']) || empty($profile['phone'])): ?>
                        <div class="address-banner">
                            <i class="fas fa-exclamation-triangle"></i>
                            <strong>Delivery address incomplete:</strong> Please add your phone number and complete street address below so your orders know where to deliver.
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
                        <div class="form-group">
                            <label for="name">Full Name (Recipient):</label>
                            <input type="text" id="name" name="name" value="<?php echo htmlspecialchars($user['name'] ?? $user['username'] ?? ''); ?>" required>
                        </div>

                        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 1rem;">
                            <div class="form-group">
                                <label for="username">Username:</label>
                                <input type="text" id="username" name="username" value="<?php echo htmlspecialchars($user['username'] ?? ''); ?>" required>
                            </div>
                            <div class="form-group">
                                <label for="email">Email:</label>
                                <input type="email" id="email" name="email" value="<?php echo htmlspecialchars($user['email'] ?? ''); ?>" required>
                            </div>
                        </div>

                        <div class="form-group">
                            <label for="phone">Contact Phone Number:</label>
                            <input type="text" id="phone" name="phone" value="<?php echo htmlspecialchars($profile['phone']); ?>" placeholder="e.g. +91 98765 43210" required>
                        </div>

                        <div class="form-group">
                            <label for="address">Default Delivery Address:</label>
                            <textarea id="address" name="address" rows="3" placeholder="House/Flat No., Street, Landmark, City, State, PIN Code" required><?php echo htmlspecialchars($profile['address']); ?></textarea>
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
                            <button type="submit" class="btn btn-success"><i class="fas fa-save"></i> Save Profile &amp; Address</button>
                            <a href="buyer-dashboard.php" class="btn btn-secondary">Back to Dashboard</a>
                        </div>
                    </form>
                </div>
            </div>
        </main>
    </div>
</body>
</html>
