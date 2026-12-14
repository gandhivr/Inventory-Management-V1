<?php
// Start session to manage user authentication and store messages
session_start();
// Include database connection for user operations
require_once 'config/database.php';
require_once 'includes/thumbnail.php'; // ps_delete_thumbnail()
require_once 'includes/activity.php'; // activity_log()

/** Username of an account, for the activity log line ('' if it doesn't exist). */
function du_username(PDO $pdo, $user_id)
{
    $stmt = $pdo->prepare("SELECT username FROM users WHERE id = ?");
    $stmt->execute([(int) $user_id]);
    return (string) $stmt->fetchColumn();
}

// Check if user is logged in and has admin privileges
// Only admin users should be able to delete other users
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    // Redirect unauthorized users to login page
    header("Location: login.php");
    exit();
}

// Deactivate, delete and restore come from the buttons on manage-users.php as a POST with a CSRF token.
// (They used to be plain links, so any other website could trigger them for a signed-in admin.)
require_once 'includes/csrf.php';
$du_action = '';
$du_id = 0;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_valid()) {
    $du_action = (isset($_POST['user_action']) && is_string($_POST['user_action'])) ? $_POST['user_action'] : '';
    $du_id = (isset($_POST['user_id']) && is_scalar($_POST['user_id'])) ? (int) $_POST['user_id'] : 0;
}
if ($du_action === '' || $du_id <= 0) {
    $_SESSION['message'] = ($_SERVER['REQUEST_METHOD'] === 'POST')
        ? 'Your session expired. Please try again.'
        : 'Please use the buttons on this page to deactivate, delete or restore a user.';
    $_SESSION['msg_type'] = 'warning';
    header('Location: manage-users.php');
    exit();
}

// Handle Soft Delete User (deactivate account)
if ($du_action === 'soft_delete') {
    $user_id = $du_id;
    
    // Prevent admin from deleting themselves
    if ($user_id == $_SESSION['user_id']) {
        $_SESSION['message'] = "You cannot delete your own account!";
        $_SESSION['msg_type'] = "danger";
        header("Location: manage-users.php");
        exit();
    }
    
    try {
        // Soft delete by updating status to 'inactive' instead of removing record
        // This preserves user data and associated records (orders, etc.)
        $stmt = $pdo->prepare("UPDATE users SET status = 'inactive', deleted_at = NOW() WHERE id = ? AND status = 'active'");
        $stmt->execute([$user_id]);
        
        if ($stmt->rowCount() > 0) {
            // Verify the update by checking the user's current status
            $checkStmt = $pdo->prepare("SELECT status FROM users WHERE id = ?");
            $checkStmt->execute([$user_id]);
            $currentStatus = $checkStmt->fetchColumn();
            
            activity_log($pdo, 'user.deactivate', 'user', (int) $user_id, du_username($pdo, $user_id));
            $_SESSION['message'] = "User account deactivated successfully! Status is now: " . $currentStatus;
            $_SESSION['msg_type'] = "warning";
        } else {
            $_SESSION['message'] = "User not found or already inactive.";
            $_SESSION['msg_type'] = "danger";
        }
    } catch (PDOException $e) {
        $_SESSION['message'] = "Error deactivating user: " . $e->getMessage();
        $_SESSION['msg_type'] = "danger";
    }
    
    header("Location: manage-users.php");
    exit();
}

// Handle Hard Delete User (permanently remove from database)
if ($du_action === 'hard_delete') {
    $user_id = $du_id;

    // Deleting an account also deletes its orders and products (database cascade), which would
    // erase sales history and revenue. Accounts with any order history can only be deactivated.
    $hist = $pdo->prepare("SELECT (SELECT COUNT(*) FROM orders WHERE user_id = ?)
                                 + (SELECT COUNT(*) FROM order_items oi JOIN products p ON p.id = oi.product_id WHERE p.supplier_id = ?)");
    $hist->execute([$user_id, $user_id]);
    if ((int) $hist->fetchColumn() > 0) {
        $_SESSION['message'] = 'This account has order history, so it cannot be deleted forever (that would erase past orders and sales). Deactivate it instead.';
        $_SESSION['msg_type'] = 'warning';
        header('Location: manage-users.php');
        exit();
    }
    
    // Prevent admin from deleting themselves
    if ($user_id == $_SESSION['user_id']) {
        $_SESSION['message'] = "You cannot delete your own account!";
        $_SESSION['msg_type'] = "danger";
        header("Location: manage-users.php");
        exit();
    }
    
    // Image file paths of this user's products, removed from disk after a successful delete
    $image_files = [];
    $hard_deleted = false;
    
    try {
        // Start transaction to ensure data integrity
        // Need to handle related records in buyer_profile and supplier_profile tables
        $pdo->beginTransaction();
        
        // Get user information before deletion
        $stmt = $pdo->prepare("SELECT username, role FROM users WHERE id = ?");
        $stmt->execute([$user_id]);
        $user = $stmt->fetch();
        
        if (!$user) {
            throw new Exception("User not found");
        }
        
        // Collect the image paths of every product owned by this user (soft-deleted ones too)
        // The foreign key cascade removes these product rows together with the user,
        // so their image and image_path columns must be read now, before they disappear
        $stmt = $pdo->prepare("SELECT image, image_path FROM products WHERE supplier_id = ?");
        $stmt->execute([$user_id]);
        foreach ($stmt->fetchAll() as $product) {
            foreach ([$product['image'], $product['image_path']] as $path) {
                if (!empty($path)) {
                    $image_files[] = $path;
                }
            }
        }
        
        // Delete related profile data based on user role
        if ($user['role'] === 'buyer') {
            // Delete buyer profile data
            $stmt = $pdo->prepare("DELETE FROM buyer_profile WHERE user_id = ?");
            $stmt->execute([$user_id]);
        } elseif ($user['role'] === 'supplier') {
            // Delete supplier profile data
            $stmt = $pdo->prepare("DELETE FROM supplier_profile WHERE user_id = ?");
            $stmt->execute([$user_id]);
        }
        
        // Delete the main user record
        $stmt = $pdo->prepare("DELETE FROM users WHERE id = ?");
        $stmt->execute([$user_id]);
        activity_log($pdo, 'user.delete', 'user', (int) $user_id, $user['username'] . ' (' . $user['role'] . ')');

        // Commit the transaction
        $pdo->commit();
        $hard_deleted = true;
        
        $_SESSION['message'] = "User '{$user['username']}' permanently deleted successfully!";
        $_SESSION['msg_type'] = "success";
        
    } catch (Exception $e) {
        // Rollback transaction on error
        $pdo->rollback();
        $_SESSION['message'] = "Error permanently deleting user: " . $e->getMessage();
        $_SESSION['msg_type'] = "danger";
    }
    
    // Remove the deleted products' image files from disk
    // This runs only after the commit succeeded, so a failed delete never loses images still in use
    if ($hard_deleted && !empty($image_files)) {
        $uploads_dir = realpath(__DIR__ . '/uploads/products');
        foreach (array_unique($image_files) as $path) {
            // realpath() returns false for missing files, which are simply skipped
            $real_path = realpath(__DIR__ . '/' . $path);
            // Safety check: only delete real files inside uploads/products, never anything else
            if ($uploads_dir === false || $real_path === false || !is_file($real_path)
                || strpos($real_path, $uploads_dir . DIRECTORY_SEPARATOR) !== 0) {
                continue;
            }
            try {
                // Keep the file if another remaining product still uses the same image path
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM products WHERE image = ? OR image_path = ?");
                $stmt->execute([$path, $path]);
                if ($stmt->fetchColumn() > 0) {
                    continue;
                }
            } catch (PDOException $e) {
                // If we cannot check, keeping the file is the safe choice
                continue;
            }
            // @ hides the PHP warning so the redirect below still works; failures are logged instead
            if (!@unlink($real_path)) {
                error_log("Could not delete product image: " . $real_path);
            } else {
                ps_delete_thumbnail($path); // and the small card-sized copy of it
            }
        }
    }
    
    header("Location: manage-users.php");
    exit();
}

// Handle Restore User (reactivate deactivated account)
if ($du_action === 'restore') {
    $user_id = $du_id;
    
    try {
        // Reactivate user by setting status back to 'active'
        // Any non-active status can be restored ('inactive' and the older 'blocked'),
        // matching the users listed under "View Inactive Users" in manage-users.php
        $stmt = $pdo->prepare("UPDATE users SET status = 'active', deleted_at = NULL WHERE id = ? AND (status IS NULL OR status <> 'active')");
        $stmt->execute([$user_id]);
        
        if ($stmt->rowCount() > 0) {
            activity_log($pdo, 'user.restore', 'user', (int) $user_id, du_username($pdo, $user_id));
            $_SESSION['message'] = "User account reactivated successfully!";
            $_SESSION['msg_type'] = "success";
        } else {
            $_SESSION['message'] = "User not found in inactive accounts.";
            $_SESSION['msg_type'] = "danger";
        }
    } catch (PDOException $e) {
        $_SESSION['message'] = "Error reactivating user: " . $e->getMessage();
        $_SESSION['msg_type'] = "danger";
    }
    
    header("Location: manage-users.php");
    exit();
}

// If accessed directly without action parameters, redirect to user management
header("Location: manage-users.php");
exit();
?>
