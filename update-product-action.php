<?php
session_start();
require_once 'config/database.php';
require_once 'includes/store.php'; // store_valid_category(), thumbnails

// Check if user is logged in and is a supplier or admin
if (!isset($_SESSION['user_id']) || ($_SESSION['role'] !== 'supplier' && $_SESSION['role'] !== 'admin')) {
    header('Location: login.php');
    exit();
}

// Safely remove an old product image file from the server.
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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Security: the request must carry this session's CSRF token (see add-product.php)
    if (!csrf_valid()) {
        $too_big = empty($_POST) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0;
        $back_id = intval($_POST['product_id'] ?? 0);
        $msg = $too_big ? 'The photo is too big to upload. Please choose a smaller image.'
                        : 'Your session expired. Please make your changes and save again.';
        header('Location: ' . ($back_id > 0 ? 'update-product.php?id=' . $back_id . '&' : 'product-list.php?') . 'error=' . urlencode($msg));
        exit();
    }
    $product_id = intval($_POST['product_id']);
    // ?? '' avoids the PHP 8.1+ "Deprecated: trim(): Passing null" message when a field is missing;
    // empty values are rejected by the validation below
    $name = trim($_POST['name'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $price = floatval($_POST['price']);
    $stock_quantity = intval($_POST['stock_quantity']);
    $is_admin = ($_SESSION['role'] === 'admin');
    $supplier_id = $_SESSION['user_id'];

    // Validation
    if (empty($name) || empty($description) || $price <= 0 || $stock_quantity < 0) {
        header("Location: update-product.php?id=$product_id&error=Please fill all fields with valid values");
        exit();
    }

    try {
        // Verify product belongs to current supplier (admins may edit any product)
        if ($is_admin) {
            $stmt = $pdo->prepare("SELECT image, category_id, supplier_id FROM products WHERE id = ?");
            $stmt->execute([$product_id]);
        } else {
            $stmt = $pdo->prepare("SELECT image, category_id, supplier_id FROM products WHERE id = ? AND supplier_id = ?");
            $stmt->execute([$product_id, $supplier_id]);
        }
        $current_product = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$current_product) {
            header('Location: product-list.php?error=Product not found');
            exit();
        }
        $supplier_id = $current_product['supplier_id']; // the owner stays the same when an admin edits

        // Category: the form always sends it ("" = no category); keep the old one if it was not sent
        $category_id = array_key_exists('category_id', $_POST)
            ? store_valid_category($pdo, $_POST['category_id'])
            : $current_product['category_id'];

        $image_path = $current_product['image']; // Keep current image by default
        $old_image_to_remove = null; // Old image file to remove once the update has been saved

        // Handle new image upload
        if (isset($_FILES['image']) && $_FILES['image']['error'] === UPLOAD_ERR_OK) {
            $upload_dir = 'uploads/products/';
            
            // Create directory if it doesn't exist
            if (!is_dir($upload_dir)) {
                mkdir($upload_dir, 0755, true);
            }

            $file_extension = strtolower(pathinfo($_FILES['image']['name'], PATHINFO_EXTENSION));
            // SVG is NOT allowed: an SVG file can contain JavaScript that runs when the image is opened
            $allowed_extensions = ['jpg', 'jpeg', 'jfif', 'png', 'gif', 'webp', 'bmp', 'tiff', 'tif'];
            
            // Validate MIME type for additional security (no image/svg+xml, for the same reason)
            $allowed_mime_types = [
                'image/jpeg', 'image/jpg', 'image/pjpeg', 'image/png', 'image/gif',
                'image/webp', 'image/bmp', 'image/x-windows-bmp',
                'image/tiff', 'image/x-tiff'
            ];
            $file_mime_type = mime_content_type($_FILES['image']['tmp_name']);

            if (in_array($file_extension, $allowed_extensions) && in_array($file_mime_type, $allowed_mime_types)) {
                $new_filename = uniqid() . '.' . $file_extension;
                $upload_path = $upload_dir . $new_filename;

                if (move_uploaded_file($_FILES['image']['tmp_name'], $upload_path)) {
                    // Delete old image if it exists - but only AFTER the database update below succeeds,
                    // so a failed update never leaves the product pointing at a deleted file
                    $old_image_to_remove = $current_product['image'];
                    $image_path = $upload_path;
                    ps_make_thumbnail($upload_path); // small copy for product cards
                }
            }
        }

        // Update product
        $stmt = $pdo->prepare("UPDATE products SET name = ?, description = ?, price = ?, stock_quantity = ?, image = ?, category_id = ? WHERE id = ? AND supplier_id = ?");
        $stmt->execute([$name, $description, $price, $stock_quantity, $image_path, $category_id, $product_id, $supplier_id]);

        // The product now uses the new image, so remove the old file (safely, inside uploads/products only)
        delete_product_image_file($pdo, $old_image_to_remove);

        header('Location: product-list.php?success=Product updated successfully');
        exit();

    } catch (PDOException $e) {
        header("Location: update-product.php?id=$product_id&error=Failed to update product. Please try again.");
        exit();
    }
} else {
    header('Location: product-list.php');
    exit();
}
?>