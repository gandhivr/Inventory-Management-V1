<?php
// Start session to access $_SESSION superglobal
session_start();
// Include file to access $pdo database object
require_once 'config/database.php';
require_once 'includes/thumbnail.php'; // ps_delete_thumbnail()
require_once 'includes/activity.php'; // activity_log()
// Check session variables with isset() and logical operators
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    // Send HTTP redirect header
    header('Location: login.php');
    // Stop script execution
    exit();
}

// Safely remove a product image file from the server.
// Only a file whose real path is inside uploads/products is removed, so a strange path saved
// in the database (for example "../config/database.php") can never delete any other file.
// A file that another product row still uses is kept, and a missing file is simply ignored.
if (!function_exists('delete_product_image_file')) {
    function delete_product_image_file($pdo, $path) {
        // Nothing to remove when no image path was saved
        if (empty($path)) {
            return;
        }
        // Keep the file if any product (active or soft deleted) still points at it
        try {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM products WHERE image = ? OR image_path = ?");
            $stmt->execute([$path, $path]);
            if ($stmt->fetchColumn() > 0) {
                return;
            }
        } catch (PDOException $e) {
            return; // If we cannot check, keeping the file is the safe choice
        }
        // realpath() gives the full real path, or false when the file or folder does not exist
        $uploads_dir = realpath(__DIR__ . '/uploads/products');
        $real_file = realpath(__DIR__ . '/' . $path);
        if ($uploads_dir !== false && $real_file !== false && is_file($real_file)
            && strpos($real_file, $uploads_dir . DIRECTORY_SEPARATOR) === 0) {
            // unlink() function deletes file from filesystem; @ hides a warning so a locked file cannot break the redirect
            if (@unlink($real_file)) {
                ps_delete_thumbnail($path); // and the small card-sized copy of it
            }
        }
    }
}

// Ternary operator with isset() and intval() for safe type conversion
$product_id = isset($_GET['id']) ? intval($_GET['id']) : 0;

// Comparison operator to validate positive integer
if ($product_id <= 0) {
    header('Location: manage-products.php');
    exit();
}

// Deleting forever needs a form POST with a CSRF token, so a plain link (or an image tag on
// another site) can't trigger it. No page links here any more; Manage Products has the buttons.
require_once 'includes/csrf.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_valid()) {
    header('Location: manage-products.php?error=' . urlencode('Use the Delete button on Manage Products to remove a product.'));
    exit();
}
// Try-catch block for exception handling
try {
    // PDO prepare() method creates prepared statement with placeholder
    // Both image columns are read: image (current) and image_path (older column that can hold a second file)
    $stmt = $pdo->prepare("SELECT name, image, image_path FROM products WHERE id = ?");
    // execute() method binds array value to placeholder
    $stmt->execute([$product_id]);
    // fetch() method returns single row as associative array
    $product = $stmt->fetch(PDO::FETCH_ASSOC);

    // Logical NOT operator to check if product exists
    if (!$product) {
        header('Location: manage-products.php?error=Product not found');
        exit();
    }

    // Products that were ever ordered stay (deleting them would also delete past order lines)
    $used = $pdo->prepare('SELECT COUNT(*) FROM order_items WHERE product_id = ?');
    $used->execute([$product_id]);
    if ((int) $used->fetchColumn() > 0) {
        header('Location: manage-products.php?error=' . urlencode('This product appears in past orders, so it cannot be deleted forever.'));
        exit();
    }

    // Second prepared statement for product deletion
    $stmt = $pdo->prepare("DELETE FROM products WHERE id = ?");
    $stmt->execute([$product_id]);
    activity_log($pdo, 'product.delete', 'product', $product_id, $product['name'] . ' (permanently deleted)');

    // Remove both image files now that the DELETE above succeeded (a failed DELETE jumps to catch).
    // The helper only deletes files that really sit inside uploads/products, never a raw database path.
    delete_product_image_file($pdo, $product['image']);
    delete_product_image_file($pdo, $product['image_path']);

    // HTTP redirect with URL parameter
    header('Location: manage-products.php?success=Product deleted successfully');
    exit();

// Catch PDOException class for database errors
} catch (PDOException $e) {
    // Optional: error_log() function writes to server error log
    // error_log("Product deletion failed for ID $product_id: " . $e->getMessage());
    
    header('Location: manage-products.php?error=Failed to delete product');
    exit();
}
?>

