<?php
// Start session to access user authentication and role information
// This enables access to $_SESSION variables set during login process
// Essential for maintaining user state and permissions across HTTP requests
session_start();

// Include database connection file to access PDO object
// PDO (PHP Data Objects) provides secure database connectivity with prepared statements
// This file typically contains database credentials and connection configuration
require_once 'config/database.php';
require_once 'includes/thumbnail.php'; // ps_make_thumbnail(), ps_delete_thumbnail()

// Check if user is logged in and has admin privileges
// This is critical security check - only admin users should be able to manage products
// Prevents unauthorized users from accessing product management functionality
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    // Redirect unauthorized users to login page
    // header() function sends HTTP redirect response to browser
    header("Location: login.php");
    // exit() stops script execution immediately to prevent further processing
    exit();
}

// Hide a product from the shop (with a reason the seller sees) or show it again: POST + CSRF.
require_once 'includes/admin.php';

/** Product name for the activity log ('' if the product doesn't exist). */
function mp_product_name(PDO $pdo, $id)
{
    $stmt = $pdo->prepare('SELECT name FROM products WHERE id = ?');
    $stmt->execute([(int) $id]);
    return (string) $stmt->fetchColumn();
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['visibility_action'])) {
    $back = admin_safe_return($_POST['return'] ?? '', 'manage-products.php');
    if (!csrf_valid()) {
        $_SESSION['message'] = 'Your session expired. Please try again.';
        $_SESSION['msg_type'] = 'danger';
    } else {
        $pid = (isset($_POST['product_id']) && is_scalar($_POST['product_id'])) ? (int) $_POST['product_id'] : 0;
        $reason = (isset($_POST['reason']) && is_string($_POST['reason'])) ? $_POST['reason'] : '';
        [$ok, $msg] = admin_set_product_hidden($pdo, $pid, $_POST['visibility_action'] === 'hide', $reason);
        $_SESSION['message'] = $msg;
        $_SESSION['msg_type'] = $ok ? 'success' : 'danger';
    }
    header('Location: ' . $back);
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
            // unlink() deletes the file; @ hides a warning so a locked file cannot break the redirect
            if (@unlink($real_file)) {
                ps_delete_thumbnail($path); // and the small card-sized copy of it
            }
        }
    }
}

// Handle Soft Delete Product (marks as deleted but keeps data)
// Soft delete preserves data for potential recovery and maintains referential integrity
// This approach is preferred for business applications where data recovery might be needed
// Delete, delete-forever and restore come from the buttons below as a POST with a CSRF token.
// (They used to be plain links, so any other website could trigger them for a signed-in admin.)
$mp_action = '';
$mp_id = 0;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['product_action'])) {
    if (!csrf_valid()) {
        $_SESSION['message'] = 'Your session expired. Please try again.';
        $_SESSION['msg_type'] = 'danger';
        header('Location: manage-products.php');
        exit();
    }
    $mp_action = is_string($_POST['product_action']) ? $_POST['product_action'] : '';
    $mp_id = (isset($_POST['product_id']) && is_scalar($_POST['product_id'])) ? (int) $_POST['product_id'] : 0;
} elseif (isset($_GET['soft_delete']) || isset($_GET['hard_delete']) || isset($_GET['restore'])) {
    // An old-style link: change nothing
    $_SESSION['message'] = 'Please use the buttons on this page to delete or restore a product.';
    $_SESSION['msg_type'] = 'warning';
    header('Location: manage-products.php');
    exit();
}
//The line if (isset($_GET['soft_delete'])) checks if a specific URL parameter named soft_
// delete exists in the current request.
if ($mp_action === 'soft_delete' && $mp_id > 0) {
    // Get product ID from URL parameter for soft deletion
    $id = $mp_id;
    try {
        // Update the product to mark it as deleted instead of removing it
        // This preserves data for potential recovery and maintains referential integrity
        // is_deleted = 1 flags the record as deleted, deleted_at stores timestamp
        // WHERE clause ensures we only soft-delete active products (is_deleted = 0)
        $stmt = $pdo->prepare("UPDATE products SET is_deleted = 1, deleted_at = NOW() WHERE id = ? AND is_deleted = 0");
        $stmt->execute([$id]);
        //Before: Product record with is_deleted = 0 and deleted_at = NULL
        //After: Same record with is_deleted = 1 and deleted_at = '2025-10-04 04:43:00'

        //The rowCount() method returns the number of rows affected by the last DELETE,
        //  INSERT, or UPDATE statement.
        // Check if any rows were affected (product existed and wasn't already deleted)
        // rowCount() returns number of affected rows - 0 means product not found or already deleted
        if ($stmt->rowCount() > 0) {
            // The product can't be bought any more, so take it out of every shopper's cart
            $pdo->prepare("DELETE FROM cart WHERE product_id = ?")->execute([$id]);
            activity_log($pdo, 'product.delete', 'product', (int) $id, mp_product_name($pdo, $id) . ' (moved to deleted items, can be restored)');
            // Set success message in session for display after redirect
            $_SESSION['message'] = "Product soft deleted successfully! (Can be restored)";
            $_SESSION['msg_type'] = "warning"; // Bootstrap alert class for styling
        } else {
            // Set error message if product wasn't found or already soft-deleted
            $_SESSION['message'] = "Product not found or already deleted.";
            $_SESSION['msg_type'] = "danger"; // Bootstrap alert class for error styling
        }
    } catch (PDOException $e) {
        // Handle database errors gracefully with user-friendly message
        // PDOException catches all database-related errors (connection, query, constraint violations)
        $_SESSION['message'] = "Error soft deleting product: " . $e->getMessage();
        $_SESSION['msg_type'] = "danger";
    }
    // Redirect back to product management page to show updated list
    header("Location: manage-products.php");
    exit(); // Stop further script execution after redirect
}

// Handle Hard Delete Product (permanently removes from database)
// Hard delete completely removes data and associated files - cannot be recovered
// Used when permanent deletion is required or for cleaning up soft-deleted items
if ($mp_action === 'hard_delete' && $mp_id > 0) {
    // Get product ID from URL parameter for permanent deletion
    //This condition checks if the hard_delete parameter exists in the URL query string. 
    //$_GET is a predefined associative array that automatically collects all variables
    //  passed to the current script via the HTTP GET method
    $id = $mp_id;
    // A product that was ever ordered is part of past orders and sales reports: deleting it forever would
    // also delete those order lines (database cascade). Such products can only be moved to deleted items.
    $used = $pdo->prepare('SELECT COUNT(*) FROM order_items WHERE product_id = ?');
    $used->execute([$id]);
    if ((int) $used->fetchColumn() > 0) {
        $_SESSION['message'] = 'This product appears in past orders, so it cannot be deleted forever. Keep it in deleted items instead.';
        $_SESSION['msg_type'] = 'warning';
        header('Location: manage-products.php' . ($_POST['from_deleted'] ?? '' ? '?show_deleted=1' : ''));
        exit();
    }
    try {
        // Get the image path before permanently deleting the record
        // We need image path to delete the physical file from server
        // Must retrieve this BEFORE deleting database record
        // Both columns are read: image (current) and image_path (older column that can hold a second file)
        $stmt = $pdo->prepare("SELECT name, image, image_path FROM products WHERE id = ?");
        $stmt->execute([$id]);
        $product = $stmt->fetch(); // Fetch single record as associative array
        
        // Permanently delete the product record from database
        // This removes all trace of the product from the database
        // Cannot be undone without database backup restoration
        $stmt = $pdo->prepare("DELETE FROM products WHERE id = ?");
        $stmt->execute([$id]);
        
        // Delete the associated image files from server if they exist
        // This prevents orphaned files from accumulating on server
        // This runs only after the DELETE above succeeded (a failed DELETE jumps to catch),
        // and the helper only removes files that really sit inside uploads/products
        if ($product) {
            activity_log($pdo, 'product.delete', 'product', (int) $id, $product['name'] . ' (permanently deleted)');
            delete_product_image_file($pdo, $product['image']);
            delete_product_image_file($pdo, $product['image_path']);
        }
        
        // Set success message for permanent deletion
        $_SESSION['message'] = "Product permanently deleted!";
        $_SESSION['msg_type'] = "success"; // Bootstrap success alert class
    } catch (PDOException $e) {
        // Handle any database errors during hard deletion process
        $_SESSION['message'] = "Error permanently deleting product: " . $e->getMessage();
        $_SESSION['msg_type'] = "danger";
    }
    header("Location: manage-products.php");
    exit();
}

// Handle Restore Product (undo soft delete)
// Restore functionality allows recovery of soft-deleted products
// This is why soft delete is valuable - provides safety net for accidental deletions
//This condition checks if the restore parameter exists in the URL query string.
if ($mp_action === 'restore' && $mp_id > 0) {
    // Get product ID from URL parameter for restoration
    $id = $mp_id;
    try {
        // Restore a soft-deleted product by setting is_deleted back to 0
        // Also clear the deleted_at timestamp to fully restore the record
        // WHERE clause ensures we only restore actually soft-deleted products
        $stmt = $pdo->prepare("UPDATE products SET is_deleted = 0, deleted_at = NULL WHERE id = ? AND is_deleted = 1");
        $stmt->execute([$id]);
        
        // Check if restoration was successful (product existed in deleted state)
        if ($stmt->rowCount() > 0) {
            activity_log($pdo, 'product.unhide', 'product', (int) $id, mp_product_name($pdo, $id) . ' (restored from deleted items)');
            $_SESSION['message'] = "Product restored successfully!";
            $_SESSION['msg_type'] = "success";
        } else {
            // Product not found in soft-deleted state
            $_SESSION['message'] = "Product not found in deleted items.";
            $_SESSION['msg_type'] = "danger";
        }
    } catch (PDOException $e) {
        // Handle database errors during restoration process
        $_SESSION['message'] = "Error restoring product: " . $e->getMessage();
        $_SESSION['msg_type'] = "danger";
    }
    header("Location: manage-products.php");
    exit();
}

// Handle Update Product
// Comprehensive product update system with image upload handling
// Processes form data from edit modal and updates database record
//this condition checks update_product query has submited via postmethode
if (isset($_POST['update_product']) && !csrf_valid()) {
    $_SESSION['message'] = 'Your session expired. Please try again.';
    $_SESSION['msg_type'] = 'danger';
    header('Location: manage-products.php');
    exit();
}
if (isset($_POST['update_product'])) {
    // Extract form data from POST request for product update
    $id = $_POST['id']; // Hidden field containing product ID
    $name = $_POST['name']; // Product name from form
    $description = $_POST['description']; // Product description
    $price = $_POST['price']; // Product price
    $stock_quantity = $_POST['stock_quantity']; // Current stock level
    // Current image path is read from the database, NOT from the hidden "current_image" form field.
    // A form field can be changed in the browser, and we must never save or delete a file path
    // that does not really belong to this product.
    try {
        $stmt = $pdo->prepare("SELECT image FROM products WHERE id = ?");
        $stmt->execute([$id]);
        $current_image = $stmt->fetchColumn() ?: ''; // '' when the product has no image
    } catch (PDOException $e) {
        $_SESSION['message'] = "Error updating product: " . $e->getMessage();
        $_SESSION['msg_type'] = "danger";
        header("Location: manage-products.php");
        exit();
    }
    $old_image_to_remove = null; // Old image file to remove once the update has been saved
    
    // Handle image upload
    // Default to keeping current image - only change if new image uploaded
    $image_path = $current_image; // Keep current image by default
    
    // Check if new image was uploaded successfully
    // $_FILES array contains uploaded file information
    // UPLOAD_ERR_OK constant means upload completed without errors
    // UPLOAD_ERR_NO_FILE means no file was selected (which is OK - we keep current image)
    if (isset($_FILES['image']) && $_FILES['image']['error'] === UPLOAD_ERR_OK) {
        // Define upload directory for product images
        $upload_dir = 'uploads/products/';
        
        // Create upload directory if it doesn't exist
        // mkdir() creates directory with 755 permissions recursively
        if (!file_exists($upload_dir)) {
            mkdir($upload_dir, 0777, true); // 0777 = read/write/execute for all, true = recursive
        }
        
        // Extract and validate file extension for security
        $file_extension = strtolower(pathinfo($_FILES['image']['name'], PATHINFO_EXTENSION));
        // SVG is NOT allowed: an SVG file can contain JavaScript that runs when the image is opened
        $allowed_types = ['jpg', 'jpeg', 'jfif', 'png', 'gif', 'webp', 'bmp', 'tiff', 'tif']; // All common image types
        
        // Also validate MIME type for additional security (no image/svg+xml, for the same reason)
        $allowed_mime_types = [
            'image/jpeg', 'image/jpg', 'image/pjpeg', 'image/png', 'image/gif',
            'image/webp', 'image/bmp', 'image/x-windows-bmp',
            'image/tiff', 'image/x-tiff'
        ];
        $file_mime_type = mime_content_type($_FILES['image']['tmp_name']);
        
        // Verify uploaded file has allowed extension AND MIME type
        if (in_array($file_extension, $allowed_types) && in_array($file_mime_type, $allowed_mime_types)) {
            // For JFIF files, keep the original extension for compatibility
            // JFIF is a JPEG variant, so we preserve the extension
            $new_filename = uniqid() . '.' . $file_extension; // uniqid() creates unique identifier
            $target_file = $upload_dir . $new_filename; // Full path for new file
            
            // Move uploaded file from temporary location to permanent location
            if (move_uploaded_file($_FILES['image']['tmp_name'], $target_file)) {
                // Delete old image if it exists to prevent orphaned files
                // It is removed only AFTER the database update below succeeds, so a failed
                // update never leaves the product pointing at a deleted file
                $old_image_to_remove = $current_image;
                $image_path = $target_file; // Update image path to new file
                ps_make_thumbnail($target_file); // small copy for product cards
            } else {
                $_SESSION['message'] = "Error uploading image file.";
                $_SESSION['msg_type'] = "danger";
            }
        } else {
            $_SESSION['message'] = "Invalid file type. Only JPG, JPEG, JFIF, PNG, and GIF images are allowed. (Detected: " . $file_extension . " / " . $file_mime_type . ")";
            $_SESSION['msg_type'] = "danger";
        }
    }
    
    try {
        // Update product record in database with new information
        // Prepared statement prevents SQL injection attacks
        $stmt = $pdo->prepare("UPDATE products SET name = ?, description = ?, price = ?, stock_quantity = ?, image = ? WHERE id = ?");
        $stmt->execute([$name, $description, $price, $stock_quantity, $image_path, $id]);
        
        // The product now uses the new image, so remove the old file (safely, inside uploads/products only)
        delete_product_image_file($pdo, $old_image_to_remove);
        
        // Success message with image info for debugging
        if ($image_path && $image_path !== $current_image) {
            $_SESSION['message'] = "Product updated successfully! Image saved to: " . $image_path;
        } else {
            $_SESSION['message'] = "Product updated successfully!";
        }
        $_SESSION['msg_type'] = "success";
    } catch (PDOException $e) {
        // Handle any database errors during update process
        $_SESSION['message'] = "Error updating product: " . $e->getMessage();
        $_SESSION['msg_type'] = "danger";
    }
    header("Location: manage-products.php");
    exit();
}

// Determine which products to show based on filter
// This creates toggle functionality between active and deleted products
// URL parameter 'show_deleted=1' switches to deleted view
$show_deleted = isset($_GET['show_deleted']) && $_GET['show_deleted'] == '1';
$show_hidden = !$show_deleted && isset($_GET['visibility']) && $_GET['visibility'] === 'hidden';

// Fetch products based on current view (active, hidden or deleted), with the seller's store and approval
$mp_select = "SELECT p.id, p.name, p.description, p.price, p.stock_quantity, p.image, p.deleted_at,
                     p.is_hidden, p.hidden_reason, p.hidden_at,
                     COALESCE(NULLIF(sp.company_name, ''), u.username, 'Unknown seller') AS store_name,
                     COALESCE(sp.approval_status, 'approved') AS approval_status, u.status AS seller_status
              FROM products p
              LEFT JOIN users u ON u.id = p.supplier_id
              LEFT JOIN supplier_profile sp ON sp.user_id = p.supplier_id";
try {
    if ($show_deleted) {
        // Soft-deleted products, most recently deleted first
        $stmt = $pdo->query("$mp_select WHERE p.is_deleted = 1 ORDER BY p.deleted_at DESC");
    } elseif ($show_hidden) {
        // Products an admin has hidden from the shop
        $stmt = $pdo->query("$mp_select WHERE p.is_deleted = 0 AND p.is_hidden = 1 ORDER BY p.hidden_at DESC");
    } else {
        // Active (non-deleted) products, newest first
        $stmt = $pdo->query("$mp_select WHERE p.is_deleted = 0 ORDER BY p.id DESC");
    }
    // Fetch all matching products as associative array
    $products = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    // Handle database errors gracefully - set empty array as fallback
    $products = [];
    $_SESSION['message'] = "Error fetching products: " . $e->getMessage();
    $_SESSION['msg_type'] = "danger";
}

// Get counts for both active and deleted products for display
// These counts are displayed in navigation buttons to show available items
try {
    // Count active products for "View Active Products" button
    $active_count = $pdo->query("SELECT COUNT(*) FROM products WHERE is_deleted = 0")->fetchColumn();
    // Count soft-deleted products for "View Deleted Products" button
    $deleted_count = $pdo->query("SELECT COUNT(*) FROM products WHERE is_deleted = 1")->fetchColumn();
    $hidden_count = $pdo->query("SELECT COUNT(*) FROM products WHERE is_deleted = 0 AND is_hidden = 1")->fetchColumn();
} catch (PDOException $e) {
    // Set counts to zero if database error occurs
    $active_count = 0;
    $deleted_count = 0;
    $hidden_count = 0;
}
$mp_return = $show_hidden ? 'manage-products.php?visibility=hidden' : 'manage-products.php';
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Products</title>
    <!-- Bootstrap 5 CSS framework for responsive design and UI components -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- Font Awesome icons library for UI icons -->
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <!-- Unified Dashboard CSS -->
    <link rel="stylesheet" href="css/professional-admin.css?v=3">
    <style>
        .product-image {
            width: 56px;
            height: 56px;
            object-fit: cover;
            border-radius: 10px;
            border: 1px solid #e2e8f0;
            cursor: pointer;
            transition: transform 0.2s ease, box-shadow 0.2s ease;
        }
        .product-image:hover {
            transform: scale(1.06);
            box-shadow: 0 4px 12px rgba(15, 23, 42, 0.14);
        }
        .no-image-placeholder {
            width: 56px;
            height: 56px;
            border-radius: 10px;
            background: #f1f5f9;
            border: 1px dashed #cbd5e1;
            display: flex;
            align-items: center;
            justify-content: center;
            color: #94a3b8;
        }
        .preview-image {
            max-width: 100%;
            max-height: 220px;
            border-radius: 10px;
            border: 1px solid #e2e8f0;
            object-fit: contain;
        }
        .deleted-row {
            background-color: #fef2f2 !important;
            opacity: 0.85;
        }
        .image-modal {
            display: none;
            position: fixed;
            z-index: 2000;
            inset: 0;
            background: rgba(15, 23, 42, 0.72);
            backdrop-filter: blur(4px);
            padding: 2rem;
            text-align: center;
        }
        .image-modal img {
            max-width: 90%;
            max-height: 85vh;
            border-radius: 12px;
            box-shadow: 0 20px 40px rgba(0, 0, 0, 0.35);
            background: #ffffff;
        }
        .table thead th {
            background: #f8fafc;
            color: #334155;
            font-weight: 600;
            border-bottom: 1px solid #e2e8f0;
        }
        .table-dark th {
            background: #f1f5f9 !important;
            color: #0f172a !important;
            border-color: #e2e8f0 !important;
        }
        /* "Hide" opens a small reason box under the button */
        .mp-hide { display: inline-block; position: relative; vertical-align: middle; }
        .mp-hide summary { list-style: none; }
        .mp-hide summary::-webkit-details-marker { display: none; }
        .mp-hide[open] form {
            position: absolute; right: 0; top: calc(100% + 6px); z-index: 20; width: 270px; text-align: left;
            background: #fff; border: 1px solid #e2e8f0; border-radius: 10px; padding: .75rem;
            box-shadow: 0 10px 24px rgba(15, 23, 42, .12);
        }
    </style>
</head>
<body class="bg-light">
    <?php include 'includes/navbar.php'; ?>
    <div class="container mt-4">
        <!-- Header -->
        <!-- Page title with icon for visual identification -->
        <div class="row mb-4">
            <div class="col-md-12">
                <h2><i class="fas fa-box"></i> Manage Products</h2>
                <hr>
            </div>
        </div>

        <!-- Navigation -->
        <!-- Navigation buttons for main actions and view switching -->
        <div class="row mb-3">
            <div class="col-md-6">
                <!-- Back to admin dashboard link -->
                <a href="admin-dashboard.php" class="btn btn-secondary">
                    <i class="fas fa-arrow-left"></i> Back to Dashboard
                </a>
                <!-- Add new product button -->
                <a href="add-product.php" class="btn btn-primary">
                    <i class="fas fa-plus"></i> Add New Product
                </a>
            </div>
            <div class="col-md-6 text-end">
                <!-- Toggle between active and deleted products view -->
                <!-- PHP conditional rendering based on current view state -->
                <?php if (!$show_deleted): ?>
                    <?php if ($show_hidden): ?>
                        <a href="manage-products.php" class="btn btn-success">
                            <i class="fas fa-box"></i> All Active Products (<?php echo $active_count; ?>)
                        </a>
                    <?php else: ?>
                        <a href="manage-products.php?visibility=hidden" class="btn btn-outline-dark">
                            <i class="fas fa-eye-slash"></i> Hidden Products (<?php echo $hidden_count; ?>)
                        </a>
                    <?php endif; ?>
                    <!-- Show "View Deleted Products" when currently showing active products -->
                    <a href="manage-products.php?show_deleted=1" class="btn btn-warning">
                        <i class="fas fa-trash"></i> View Deleted Products (<?php echo $deleted_count; ?>)
                    </a>
                <?php else: ?>
                    <!-- Show "View Active Products" when currently showing deleted products -->
                    <a href="manage-products.php" class="btn btn-success">
                        <i class="fas fa-box"></i> View Active Products (<?php echo $active_count; ?>)
                    </a>
                <?php endif; ?>
            </div>
        </div>

        <!-- Alert Messages -->
        <!-- Display success/error messages stored in session -->
        <?php if (isset($_SESSION['message'])): ?>
            <!-- Bootstrap alert component with dynamic styling based on message type -->
            <div class="alert alert-<?php echo $_SESSION['msg_type']; ?> alert-dismissible fade show" role="alert">
                <?php
                // Display message and immediately clear from session to prevent re-display
                // (escaped: messages can contain product names, which sellers type)
                echo htmlspecialchars((string) $_SESSION['message'], ENT_QUOTES, 'UTF-8');
                unset($_SESSION['message']); // Clear message
                unset($_SESSION['msg_type']); // Clear message type
                ?>
                <!-- Dismissible alert close button -->
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <!-- Products Table -->
        <!-- Main content area displaying product list in table format -->
        <div class="row">
            <div class="col-md-12">
                <div class="card">
                    <!-- Card header with dynamic title based on current view -->
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <h5>
                            <?php if ($show_deleted): ?>
                                <!-- Title for deleted products view -->
                                <i class="fas fa-trash text-warning"></i> Deleted Products (<?php echo count($products); ?> total)
                            <?php elseif ($show_hidden): ?>
                                <i class="fas fa-eye-slash text-secondary"></i> Hidden from the shop (<?php echo count($products); ?> total)
                            <?php else: ?>
                                <!-- Title for active products view -->
                                <i class="fas fa-box text-success"></i> Active Products (<?php echo count($products); ?> total)
                            <?php endif; ?>
                        </h5>
                    </div>
                    <div class="card-body">
                        <!-- Handle empty product list with appropriate messaging -->
                        <?php if (empty($products)): ?>
                            <div class="text-center py-4">
                                <?php if ($show_deleted): ?>
                                    <!-- Empty state for deleted products -->
                                    <i class="fas fa-trash fa-4x text-muted"></i>
                                    <h4 class="mt-3">No Deleted Products</h4>
                                    <p>All products are currently active.</p>
                                <?php else: ?>
                                    <!-- Empty state for active products -->
                                    <i class="fas fa-box-open fa-4x text-muted"></i>
                                    <h4 class="mt-3">No Products Found</h4>
                                    <p>Start by adding your first product.</p>
                                    <a href="add-product.php" class="btn btn-primary">Add Product</a>
                                <?php endif; ?>
                            </div>
                        <?php else: ?>
                            <!-- Product table when products exist -->
                            <div class="table-responsive">
                                <table class="table table-striped table-hover">
                                    <!-- Table header with column titles -->
                                    <thead class="table-dark">
                                        <tr>
                                            <th>ID</th>
                                            <th>Image</th>
                                            <th>Name</th>
                                            <th>Description</th>
                                            <th>Price</th>
                                            <th>Stock</th>
                                            <!-- Conditional column for deletion timestamp -->
                                            <?php if ($show_deleted): ?>
                                                <th>Deleted At</th>
                                            <?php endif; ?>
                                            <th>Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <!-- Loop through products array to display each product -->
                                        <?php foreach ($products as $product): ?>
                                            <!-- Apply special styling for deleted products -->
                                            <tr <?php echo $show_deleted ? 'class="deleted-row"' : ''; ?>>
                                                <!-- Product ID column -->
                                                <td><strong><?php echo $product['id']; ?></strong></td>
                                                <!-- Product image column with fallback for missing images -->
                                                <td>
                                                    <?php if (!empty($product['image']) && file_exists($product['image'])): ?>
                                                        <!-- Display actual product image -->
                                                        <img src="<?php echo htmlspecialchars($product['image']); ?>" 
                                                             alt="<?php echo htmlspecialchars($product['name']); ?>" 
                                                             class="product-image"
                                                             data-image-src="<?php echo htmlspecialchars($product['image'], ENT_QUOTES); ?>"
                                                             data-product-name="<?php echo htmlspecialchars($product['name'], ENT_QUOTES); ?>"
                                                             onclick="showImageModalSafe(this)"
                                                             title="Click to enlarge">
                                                    <?php else: ?>
                                                        <!-- Display placeholder when no image available -->
                                                        <div class="no-image-placeholder" title="No image available">
                                                            <i class="fas fa-image"></i>
                                                        </div>
                                                    <?php endif; ?>
                                                </td>
                                                <!-- Product name with XSS protection -->
                                                <td>
                                                    <strong><?php echo htmlspecialchars($product['name']); ?></strong>
                                                    <small class="d-block text-muted"><i class="fas fa-store"></i> <?php echo htmlspecialchars($product['store_name']); ?></small>
                                                    <?php if ((int) $product['is_hidden'] === 1): ?>
                                                        <span class="badge bg-dark mt-1"><i class="fas fa-eye-slash"></i> Hidden</span>
                                                        <small class="d-block text-danger"><?php echo htmlspecialchars($product['hidden_reason']); ?></small>
                                                    <?php endif; ?>
                                                    <?php if ($product['approval_status'] !== 'approved'): ?>
                                                        <span class="badge bg-warning text-dark mt-1">Store <?php echo $product['approval_status'] === 'rejected' ? 'rejected' : 'not approved yet'; ?></span>
                                                    <?php endif; ?>
                                                    <?php if ($product['seller_status'] !== null && $product['seller_status'] !== 'active'): ?>
                                                        <span class="badge bg-secondary mt-1">Seller account <?php echo htmlspecialchars($product['seller_status'] ?: 'inactive'); ?></span>
                                                    <?php endif; ?>
                                                </td>
                                                <!-- Truncated description (first 50 characters) -->
                                                <td><?php
                                                    // description can be NULL in the database; ?? '' avoids PHP 8.1+ null notices from substr()/htmlspecialchars()
                                                    echo htmlspecialchars(substr($product['description'] ?? '', 0, 50)) . '...'; ?></td>
                                                <!-- Formatted price display -->
                                                <td><span class="text-success fw-bold">₹<?php echo number_format($product['price'], 2); ?></span></td>
                                                <!-- Stock status with colored badges -->
                                                <td>
                                                    <?php if ($product['stock_quantity'] > 0): ?>
                                                        <!-- In stock badge (green) -->
                                                        <span class="badge bg-success"><?php echo $product['stock_quantity']; ?> in stock</span>
                                                    <?php else: ?>
                                                        <!-- Out of stock badge (red) -->
                                                        <span class="badge bg-danger">Out of Stock</span>
                                                    <?php endif; ?>
                                                </td>
                                                <!-- Conditional deletion timestamp column -->
                                                <?php if ($show_deleted): ?>
                                                    <td>
                                                        <small class="text-muted">
                                                            <!-- Format deletion timestamp for display -->
                                                            <?php
                                                            // deleted_at can be NULL (the column allows it) and strtotime(null) gives a PHP 8.1+ notice, so show N/A instead
                                                            echo !empty($product['deleted_at']) ? date('M j, Y g:i A', strtotime($product['deleted_at'])) : 'N/A'; ?>
                                                        </small>
                                                    </td>
                                                <?php endif; ?>
                                                <!-- Action buttons column with conditional display -->
                                                <td>
                                                    <?php if ($show_deleted): ?>
                                                        <!-- Actions for deleted products -->
                                                        <!-- Restore button -->
                                                        <form method="POST" action="manage-products.php" class="d-inline" onsubmit="return confirm('Are you sure you want to restore this product?')"><?php echo csrf_field(); ?><input type="hidden" name="product_action" value="restore"><input type="hidden" name="product_id" value="<?php echo (int) $product['id']; ?>"><button type="submit" class="btn btn-sm btn-success" title="Restore Product"><i class="fas fa-undo"></i></button></form>
                                                        <!-- Permanent delete button -->
                                                        <form method="POST" action="manage-products.php" class="d-inline" onsubmit="return confirm('Are you sure you want to PERMANENTLY delete this product? This action cannot be undone!')"><?php echo csrf_field(); ?><input type="hidden" name="product_action" value="hard_delete"><input type="hidden" name="product_id" value="<?php echo (int) $product['id']; ?>"><button type="submit" class="btn btn-sm btn-danger" title="Permanently Delete"><i class="fas fa-times"></i></button></form>
                                                    <?php else: ?>
                                                        <!-- Actions for active products -->
                                                        <!-- Edit button (triggers JavaScript modal) -->
                                                        <button class="btn btn-sm btn-primary" 
                                                                data-product-id="<?php echo $product['id']; ?>"
                                                                data-product-name="<?php echo htmlspecialchars($product['name'], ENT_QUOTES); ?>"
                                                                data-product-description="<?php echo htmlspecialchars($product['description'] ?? '', ENT_QUOTES); ?>"
                                                                data-product-price="<?php echo $product['price']; ?>"
                                                                data-product-stock="<?php echo $product['stock_quantity']; ?>"
                                                                data-product-image="<?php echo htmlspecialchars($product['image'] ?? '', ENT_QUOTES); ?>"
                                                                onclick="editProductSafe(this)"
                                                                title="Edit Product">
                                                            <i class="fas fa-edit"></i>
                                                        </button>
                                                        <!-- Hide from the shop (reason required) / show again: POST + CSRF -->
                                                        <?php if ((int) $product['is_hidden'] === 1): ?>
                                                            <form method="POST" action="manage-products.php" class="d-inline">
                                                                <?php echo csrf_field(); ?>
                                                                <input type="hidden" name="visibility_action" value="unhide">
                                                                <input type="hidden" name="product_id" value="<?php echo (int) $product['id']; ?>">
                                                                <input type="hidden" name="return" value="<?php echo htmlspecialchars($mp_return); ?>">
                                                                <button type="submit" class="btn btn-sm btn-outline-success" title="Show in the shop again"><i class="fas fa-eye"></i> Show</button>
                                                            </form>
                                                        <?php else: ?>
                                                            <details class="mp-hide">
                                                                <summary class="btn btn-sm btn-outline-dark" title="Hide from the shop"><i class="fas fa-eye-slash"></i> Hide</summary>
                                                                <form method="POST" action="manage-products.php">
                                                                    <?php echo csrf_field(); ?>
                                                                    <input type="hidden" name="visibility_action" value="hide">
                                                                    <input type="hidden" name="product_id" value="<?php echo (int) $product['id']; ?>">
                                                                    <input type="hidden" name="return" value="<?php echo htmlspecialchars($mp_return); ?>">
                                                                    <label class="form-label small mb-1" for="hide-<?php echo (int) $product['id']; ?>">Reason (the seller sees this)</label>
                                                                    <input type="text" class="form-control form-control-sm mb-2" id="hide-<?php echo (int) $product['id']; ?>" name="reason" maxlength="255" required placeholder="e.g. Photo does not match the product">
                                                                    <button type="submit" class="btn btn-sm btn-dark">Hide product</button>
                                                                </form>
                                                            </details>
                                                        <?php endif; ?>
                                                        <!-- Soft delete button -->
                                                        <form method="POST" action="manage-products.php" class="d-inline" onsubmit="return confirm('Are you sure you want to soft delete this product? It can be restored later.')"><?php echo csrf_field(); ?><input type="hidden" name="product_action" value="soft_delete"><input type="hidden" name="product_id" value="<?php echo (int) $product['id']; ?>"><button type="submit" class="btn btn-sm btn-warning" title="Soft Delete (Recoverable)"><i class="fas fa-archive"></i></button></form>
                                                        <!-- Hard delete button -->
                                                        <form method="POST" action="manage-products.php" class="d-inline" onsubmit="return confirm('Are you sure you want to PERMANENTLY delete this product? This action cannot be undone!')"><?php echo csrf_field(); ?><input type="hidden" name="product_action" value="hard_delete"><input type="hidden" name="product_id" value="<?php echo (int) $product['id']; ?>"><button type="submit" class="btn btn-sm btn-danger" title="Permanently Delete"><i class="fas fa-trash"></i></button></form>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Edit Product Modal (same as original) -->
    <!-- Bootstrap modal for editing product information -->
    <div class="modal fade" id="editModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <!-- Modal header with title and close button -->
                <div class="modal-header">
                    <h5 class="modal-title"><i class="fas fa-edit"></i> Edit Product</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <!-- Form for product editing with file upload capability -->
                <form method="POST" enctype="multipart/form-data">
                    <?php echo csrf_field(); ?>
                    <div class="modal-body">
                        <!-- Hidden fields for product ID and current image path -->
                        <input type="hidden" name="id" id="edit_id">
                        <input type="hidden" name="current_image" id="current_image">
                        
                        <div class="row">
                            <!-- Left column - text inputs -->
                            <div class="col-md-6">
                                <!-- Product name input -->
                                <div class="mb-3">
                                    <label for="edit_name" class="form-label">Product Name</label>
                                    <input type="text" class="form-control" name="name" id="edit_name" required>
                                </div>
                                
                                <!-- Product description textarea -->
                                <div class="mb-3">
                                    <label for="edit_description" class="form-label">Description</label>
                                    <textarea class="form-control" name="description" id="edit_description" rows="4" required></textarea>
                                </div>
                                
                                <div class="row">
                                    <!-- Price input -->
                                    <div class="col-md-6">
                                        <div class="mb-3">
                                            <label for="edit_price" class="form-label">Price (₹)</label>
                                            <input type="number" class="form-control" name="price" id="edit_price" step="0.01" required>
                                        </div>
                                    </div>
                                    <!-- Stock quantity input -->
                                    <div class="col-md-6">
                                        <div class="mb-3">
                                            <label for="edit_stock" class="form-label">Stock Quantity</label>
                                            <input type="number" class="form-control" name="stock_quantity" id="edit_stock" required>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            
                            <!-- Right column - image upload and preview -->
                            <div class="col-md-6">
                                <!-- Image preview container -->
                                <div id="image_preview" class="mb-3">
                                    <!-- Current image will be shown here via JavaScript -->
                                </div>
                                
                                <!-- Image file input -->
                                <div class="mb-3">
                                    <label for="edit_image" class="form-label" style="color: #f8fafc !important; font-weight: 600;">Choose File</label>
                                    <!-- SVG is not offered because SVG files can contain scripts; exact image types are listed
                                         instead of image/* because image/* would also let the file picker choose SVG files -->
                                    <input type="file" class="form-control" name="image" id="edit_image" accept=".jpg,.jpeg,.jfif,.png,.gif,.webp,.bmp,.tiff,.tif,image/jpeg,image/png,image/gif,image/webp,image/bmp,image/tiff" onchange="previewImage(this)" style="display: block !important; visibility: visible !important; opacity: 1 !important; height: auto !important;">
                                    <small class="text-muted" style="color: #cbd5e1 !important; display: block; margin-top: 0.5rem;">Leave empty to keep current image. Supported: JPG, PNG, GIF, WebP, BMP, TIFF. Max size: 2MB</small>
                                </div>
                            </div>
                        </div>
                    </div>
                    <!-- Modal footer with action buttons -->
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                            <i class="fas fa-times"></i> Cancel
                        </button>
                        <button type="submit" name="update_product" class="btn btn-primary">
                            <i class="fas fa-save"></i> Update Product
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Image Modal for enlarged view -->
    <div id="imageModal" class="image-modal" onclick="hideImageModal()">
        <img id="modalImage" src="" alt="">
    </div>

    <!-- Bootstrap JavaScript bundle for modal and other interactive components -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // NEW SAFE FUNCTION: Reads data from HTML data attributes instead of inline parameters
        // This prevents JavaScript injection and handles special characters properly
        function editProductSafe(button) {
            // Get data from data attributes (automatically HTML-decoded by browser)
            const id = button.getAttribute('data-product-id');
            const name = button.getAttribute('data-product-name');
            const description = button.getAttribute('data-product-description');
            const price = button.getAttribute('data-product-price');
            const stock = button.getAttribute('data-product-stock');
            const imagePath = button.getAttribute('data-product-image');
            
            // Call the original function with safe data
            editProduct(id, name, description, price, stock, imagePath);
        }
        
        // JavaScript function to populate edit modal with product data
        // Called when edit button is clicked on any product row
        function editProduct(id, name, description, price, stock, imagePath) {
            // Populate hidden and visible form fields with current product data
            document.getElementById('edit_id').value = id;
            document.getElementById('edit_name').value = name;
            document.getElementById('edit_description').value = description;
            document.getElementById('edit_price').value = price;
            document.getElementById('edit_stock').value = stock;
            document.getElementById('current_image').value = imagePath || '';
            
            // Show current image in preview area
            const previewDiv = document.getElementById('image_preview');
            if (imagePath && imagePath.trim() !== '') {
                // Display current product image
                previewDiv.innerHTML = `
                    <div class="card">
                        <div class="card-header">
                            <small class="text-muted">Current Image:</small>
                        </div>
                        <div class="card-body text-center">
                            <img src="${imagePath}" class="preview-image" alt="Current Product Image" onerror="this.style.display='none'; this.parentNode.innerHTML='<div class=text-danger>Image not found</div>'">
                        </div>
                    </div>
                `;
            } else {
                // Show message when no image is available
                previewDiv.innerHTML = `
                    <div class="alert alert-info">
                        <i class="fas fa-info-circle"></i> No image currently uploaded
                    </div>
                `;
            }
            
            // Show the modal using Bootstrap's JavaScript API
            var modal = new bootstrap.Modal(document.getElementById('editModal'));
            modal.show();
        }
        
        // JavaScript function to preview newly selected image before upload
        // Called when user selects new image file in edit modal
        function previewImage(input) {
            const previewDiv = document.getElementById('image_preview');
            
            // Check if file was selected and is accessible
            if (input.files && input.files[0]) {
                // Create FileReader to read selected image file
                const reader = new FileReader();
                
                // Define what happens when file is successfully read
                reader.onload = function(e) {
                    // Display preview of new image
                    previewDiv.innerHTML = `
                        <div class="card border-success">
                            <div class="card-header bg-success text-white">
                                <small>New Image Preview:</small>
                            </div>
                            <div class="card-body text-center">
                                <img src="${e.target.result}" class="preview-image" alt="New Product Image">
                            </div>
                        </div>
                    `;
                }
                
                // Start reading the selected file as data URL for preview
                reader.readAsDataURL(input.files[0]);
            }
        }
        
        // Safe wrapper for image modal - reads from data attributes
        function showImageModalSafe(element) {
            const imageSrc = element.getAttribute('data-image-src');
            const productName = element.getAttribute('data-product-name');
            showImageModal(imageSrc, productName);
        }
        
        // Function to show image in modal for enlarged view
        function showImageModal(imageSrc, productName) {
            const modal = document.getElementById('imageModal');
            const modalImage = document.getElementById('modalImage');
            
            modalImage.src = imageSrc;
            modalImage.alt = productName;
            modal.style.display = 'block';
            
            // Prevent body scrolling when modal is open
            document.body.style.overflow = 'hidden';
        }
        
        // Function to hide image modal
        function hideImageModal() {
            const modal = document.getElementById('imageModal');
            modal.style.display = 'none';
            
            // Restore body scrolling
            document.body.style.overflow = 'auto';
        }
        
        // Close modal with Escape key
        document.addEventListener('keydown', function(event) {
            if (event.key === 'Escape') {
                hideImageModal();
            }
        });
    </script>
</body>
</html>