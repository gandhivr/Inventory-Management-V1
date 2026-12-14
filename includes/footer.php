<?php
/**
 * Storefront footer. Include it at the end of <body> on shopper-facing pages.
 * Uses $footer_categories when the page already loaded the category list (saves a query).
 */
$ft_logged_in = isset($_SESSION['user_id']);
$ft_role = $ft_logged_in ? ($_SESSION['role'] ?? '') : 'guest';
$ft_categories = (isset($footer_categories) && is_array($footer_categories)) ? $footer_categories : [];
$ft_categories = array_values(array_filter($ft_categories, function ($c) {
    return (int) ($c['product_count'] ?? 0) > 0;
}));
?>
<footer class="st-footer">
    <div class="st-container">
        <div class="st-footer-grid">
            <div>
                <div class="st-footer-brand"><span><i class="fas fa-shopping-bag"></i></span> ProStock</div>
                <p>An online marketplace where independent sellers list their products and manage stock, and shoppers buy from all of them in one cart.</p>
            </div>
            <div>
                <h3>Shop</h3>
                <ul>
                    <li><a href="product-list.php">All products</a></li>
                    <?php foreach (array_slice($ft_categories, 0, 5) as $fc): ?>
                        <li><a href="product-list.php?category=<?php echo (int) $fc['id']; ?>"><?php echo htmlspecialchars($fc['name'], ENT_QUOTES, 'UTF-8'); ?></a></li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <div>
                <h3>Your account</h3>
                <ul>
                    <?php if (!$ft_logged_in): ?>
                        <li><a href="login.php">Sign in</a></li>
                        <li><a href="register.php">Create an account</a></li>
                    <?php elseif ($ft_role === 'buyer'): ?>
                        <li><a href="cart.php">My cart</a></li>
                        <li><a href="buyer-orders.php">My orders</a></li>
                        <li><a href="buyer-profile.php">Profile</a></li>
                    <?php elseif ($ft_role === 'supplier'): ?>
                        <li><a href="supplier-dashboard.php">Seller Hub</a></li>
                        <li><a href="supplier-orders.php">Orders</a></li>
                        <li><a href="supplier-products.php">Stock &amp; prices</a></li>
                        <li><a href="supplier-import.php">Import products</a></li>
                    <?php elseif ($ft_role === 'admin'): ?>
                        <li><a href="admin-dashboard.php">Admin dashboard</a></li>
                        <li><a href="manage-products.php">Manage products</a></li>
                    <?php endif; ?>
                    <?php if ($ft_logged_in): ?>
                        <li><a href="logout.php">Log out</a></li>
                    <?php endif; ?>
                </ul>
            </div>
            <div>
                <h3>Sell on ProStock</h3>
                <ul>
                    <?php if (!$ft_logged_in): ?>
                        <li><a href="register.php">Open a seller account</a></li>
                    <?php endif; ?>
                    <li><a href="index.php#stores">Browse stores</a></li>
                    <?php if ($ft_role === 'supplier'): ?>
                        <li><a href="add-product.php">Add a product</a></li>
                    <?php endif; ?>
                </ul>
            </div>
        </div>
        <div class="st-footer-bottom">
            <span>&copy; <?php echo date('Y'); ?> ProStock</span>
            <span>Prices in Indian Rupees (₹)</span>
        </div>
    </div>
</footer>
