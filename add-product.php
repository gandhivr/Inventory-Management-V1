<?php
session_start();
require_once 'config/database.php';
require_once 'includes/store.php'; // categories + thumbnails

// Check if user is logged in and is a supplier or admin
if (!isset($_SESSION['user_id']) || ($_SESSION['role'] !== 'supplier' && $_SESSION['role'] !== 'admin')) {
    header('Location: login.php');
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Security: only accept the form from our own page (CSRF token). When the photo is bigger
    // than the server allows, PHP drops every field, so the token is missing too: say that instead.
    if (!csrf_valid()) {
        $too_big = empty($_POST) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0;
        header('Location: add-product.php?error=' . urlencode($too_big
            ? 'The photo is too big to upload. Please choose a smaller image.'
            : 'Your session expired. Please fill in the form and try again.'));
        exit();
    }
    // ?? '' avoids the PHP 8.1+ "Deprecated: trim(): Passing null" message when a field is missing
    // (for example when the upload was too big); empty values are rejected by the validation below
    $name = trim($_POST['name'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $price = floatval($_POST['price']);
    $stock_quantity = intval($_POST['stock_quantity']);
    $category_id = store_valid_category($pdo, $_POST['category_id'] ?? null);

    // Handle supplier ID - if admin, use selected supplier, if supplier, use their own ID
    if ($_SESSION['role'] === 'admin') {
        $supplier_id = isset($_POST['supplier_id']) ? intval($_POST['supplier_id']) : 0;
        if ($supplier_id <= 0) {
            header('Location: add-product.php?error=Please select a supplier');
            exit();
        }
    } else {
        $supplier_id = $_SESSION['user_id'];
    }

    // Validation
    if (empty($name) || empty($description) || $price <= 0 || $stock_quantity < 0) {
        header('Location: add-product.php?error=Please fill all fields with valid values');
        exit();
    }
    if ($category_id === null) {
        header('Location: add-product.php?error=Please choose a category so shoppers can find your product');
        exit();
    }
     // Handle image upload
    $image_path = null;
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
                $image_path = $upload_path;
                ps_make_thumbnail($upload_path); // small copy for product cards (skipped if GD is missing)
            }
        }
    }

    try {
        $stmt = $pdo->prepare("INSERT INTO products (name, description, price, stock_quantity, image, supplier_id, category_id) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$name, $description, $price, $stock_quantity, $image_path, $supplier_id, $category_id]);

        header('Location: add-product.php?success=Product added successfully');
        exit();

    } catch (PDOException $e) {
        // Log the actual error for debugging
        error_log("Product insertion error: " . $e->getMessage());
         
        // Check for specific error types
        if ($e->getCode() == '23000') {
            header('Location: add-product.php?error=Database constraint error. Please check your data.');
        } elseif (strpos($e->getMessage(), 'products') !== false) {
            header('Location: add-product.php?error=Products table error. Please run setup.php');
        } else {
            header('Location: add-product.php?error=Database error: ' . urlencode($e->getMessage()));
        }
        exit();
    }
}

// If we reach here, it's a GET request - show the form
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Add Product - Inventory Management System</title>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <link rel="stylesheet" href="css/base.css?v=4">
    <link rel="stylesheet" href="css/add-product.css">
    <link rel="stylesheet" href="css/ecommerce-theme.css?v=1">
    <style>
        body {
            background: var(--ec-bg, #f8fafc);
            color: var(--ec-text, #0f172a);
            font-family: var(--ec-font, 'Inter', sans-serif);
            min-height: 100vh;
            margin: 0;
        }
        .container {
            max-width: 960px;
            margin: 0 auto;
            padding: 1.5rem 1.25rem 3rem;
        }
        .page-header {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 14px;
            padding: 1.5rem 2rem;
            margin-bottom: 1.5rem;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 1rem;
            box-shadow: 0 1px 3px rgba(15, 23, 42, 0.06);
        }
        .page-header h2 {
            margin: 0;
            font-size: 1.5rem;
            font-weight: 700;
            color: #0f172a;
        }
        .form-container {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 14px;
            padding: 2rem;
            box-shadow: 0 1px 3px rgba(15, 23, 42, 0.06);
        }
        .product-form .form-group label {
            color: #0f172a;
            font-weight: 600;
            font-size: 0.9rem;
            margin-bottom: 0.4rem;
            display: block;
        }
        .product-form input[type="text"],
        .product-form input[type="number"],
        .product-form input[type="file"],
        .product-form textarea,
        .product-form select {
            width: 100%;
            padding: 0.7rem 0.9rem;
            border: 1px solid #cbd5e1;
            border-radius: 10px;
            background: #ffffff;
            color: #0f172a;
            font-size: 0.95rem;
            box-sizing: border-box;
        }
        .product-form input:focus,
        .product-form textarea:focus,
        .product-form select:focus {
            outline: none;
            border-color: #2563eb;
            box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.14);
        }
        .alert-error {
            background: #fef2f2;
            border: 1px solid #fecaca;
            color: #991b1b;
            padding: 0.9rem 1.1rem;
            border-radius: 10px;
            margin-bottom: 1.25rem;
        }
        .alert-success {
            background: #ecfdf5;
            border: 1px solid #a7f3d0;
            color: #065f46;
            padding: 0.9rem 1.1rem;
            border-radius: 10px;
            margin-bottom: 1.25rem;
        }
        .btn, .btn-primary, .btn-secondary {
            display: inline-flex;
            align-items: center;
            gap: 0.45rem;
            padding: 0.65rem 1.25rem;
            border-radius: 10px;
            font-weight: 600;
            font-size: 0.9rem;
            text-decoration: none;
            cursor: pointer;
            border: 1px solid transparent;
        }
        .btn-primary {
            background: #2563eb;
            color: #ffffff;
        }
        .btn-primary:hover { background: #1d4ed8; }
        .btn-secondary {
            background: #f1f5f9;
            color: #334155;
            border-color: #cbd5e1;
        }
        .btn-secondary:hover { background: #e2e8f0; }
    </style>
</head>
<body>
    <?php include 'includes/navbar.php'; ?>
    <div class="container">

        <main>
            <div class="form-container">
                <h2>Add New Product</h2>
                
                <?php if (isset($_GET['error'])): ?>
                    <div class="alert alert-error">
                        <?php echo htmlspecialchars($_GET['error']); ?>
                    </div>
                <?php endif; ?>

                <?php if (isset($_GET['success'])): ?>
                    <div class="alert alert-success">
                        <?php echo htmlspecialchars($_GET['success']); ?>
                    </div>
                <?php endif; ?>

                <form action="add-product.php" method="POST" enctype="multipart/form-data" class="product-form">
                    <?php echo csrf_field(); ?>
                    <div class="form-group">
                        <label for="name">Product Name *</label>
                        <input type="text" id="name" name="name" required>
                    </div>

                    <div class="form-group">
                        <label for="description">Description *</label>
                        <textarea id="description" name="description" rows="4" required></textarea>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label for="price">Price (₹) *</label>
                            <input type="number" id="price" name="price" step="0.01" min="0.01" required>
                        </div>

                        <div class="form-group">
                            <label for="stock_quantity">Stock Quantity *</label>
                            <input type="number" id="stock_quantity" name="stock_quantity" min="0" required>
                        </div>
                    </div>

                    <div class="form-group">
                        <label for="category_id">Category *</label>
                        <select id="category_id" name="category_id" required>
                            <option value="">Choose a category</option>
                            <?php echo store_category_options($pdo); ?>
                        </select>
                        <small>Shoppers filter the shop by category, so pick the closest one.</small>
                    </div>

                    <?php if ($_SESSION['role'] === 'admin'): ?>
                        <div class="form-group">
                            <label for="supplier_id">Supplier *</label>
                            <select id="supplier_id" name="supplier_id" required>
                                <option value="">Select Supplier</option>
                                <?php
                                // Fetch suppliers for admin
                                $stmt = $pdo->query("SELECT id, username, name FROM users WHERE role = 'supplier' AND status = 'active'");
                                $suppliers = $stmt->fetchAll(PDO::FETCH_ASSOC);
                                foreach ($suppliers as $supplier):
                                ?>
                                    <option value="<?php echo $supplier['id']; ?>">
                                        <?php echo htmlspecialchars($supplier['name'] . ' (' . $supplier['username'] . ')'); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php endif; ?>

                    <div class="form-group">
                        <label for="image">Product Image</label>
                        <!-- SVG is not offered because SVG files can contain scripts; exact image types are listed
                             instead of image/* because image/* would also let the file picker choose SVG files -->
                        <input type="file" id="image" name="image" accept=".jpg,.jpeg,.jfif,.png,.gif,.webp,.bmp,.tiff,.tif,image/jpeg,image/png,image/gif,image/webp,image/bmp,image/tiff">
                        <small>Supported formats: JPG, JPEG, PNG, GIF, WebP, BMP, TIFF. Max size: 2MB</small>
                    </div>

                    <div class="form-actions">
                        <button type="submit" class="btn btn-primary">
                            <i class="fas fa-plus"></i> Add Product
                        </button>
                        <a href="<?php echo $_SESSION['role'] === 'admin' ? 'manage-products.php' : 'product-list.php'; ?>" class="btn btn-secondary">
                            <i class="fas fa-arrow-left"></i> Back to Products
                        </a>
                    </div>
                </form>
            </div>
        </main>
    </div>
</body>
</html>