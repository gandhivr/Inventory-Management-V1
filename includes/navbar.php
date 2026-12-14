<?php
/**
 * Shared Role-Aware E-Commerce Navigation Bar
 * Cleanly separates Guest, Buyer, Supplier, and Admin workspaces.
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$ec_logged_in = isset($_SESSION['user_id']);
$ec_role = $ec_logged_in ? ($_SESSION['role'] ?? 'guest') : 'guest';
$ec_username = $ec_logged_in ? ($_SESSION['username'] ?? 'User') : 'Guest';
$ec_current_page = basename($_SERVER['PHP_SELF'] ?? 'index.php');

// Fetch live cart item count for buyers
$ec_cart_count = 0;
if ($ec_logged_in && $ec_role === 'buyer') {
    try {
        if (!isset($pdo)) {
            require_once __DIR__ . '/../config/database.php';
        }
        if (isset($pdo)) {
            $ec_stmt = $pdo->prepare('SELECT COALESCE(SUM(quantity), 0) FROM cart WHERE user_id = ?');
            $ec_stmt->execute([$_SESSION['user_id']]);
            $ec_cart_count = (int) $ec_stmt->fetchColumn();
        }
    } catch (Throwable $e) {
        $ec_cart_count = 0;
    }
}

// Number of saved products (wishlist) for buyers; 0 if the wishlist table doesn't exist yet
$ec_wish_count = 0;
if ($ec_logged_in && $ec_role === 'buyer' && isset($pdo)) {
    try {
        $ec_stmt = $pdo->prepare('SELECT COUNT(*) FROM wishlist WHERE user_id = ?');
        $ec_stmt->execute([$_SESSION['user_id']]);
        $ec_wish_count = (int) $ec_stmt->fetchColumn();
    } catch (Throwable $e) {
        $ec_wish_count = 0;
    }
}

// Shoppers (guests and buyers) also get a search box and a row of category links under the header
$ec_shopper = ($ec_role === 'guest' || $ec_role === 'buyer');
$ec_search_value = (isset($_GET['search']) && is_string($_GET['search'])) ? $_GET['search'] : '';
$ec_categories = [];
$ec_active_category = (isset($_GET['category']) && is_string($_GET['category'])) ? (int) $_GET['category'] : 0;
if ($ec_shopper) {
    try {
        if (!isset($pdo)) {
            require_once __DIR__ . '/../config/database.php';
        }
        if (isset($pdo)) {
            require_once __DIR__ . '/store.php'; // STORE_VISIBLE_SQL: only categories with products for sale
            $ec_categories = $pdo->query("
                SELECT c.id, c.name FROM categories c
                WHERE EXISTS (SELECT 1 FROM products p JOIN users u ON u.id = p.supplier_id
                              WHERE p.category_id = c.id AND " . STORE_VISIBLE_SQL . ")
                ORDER BY c.id
            ")->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (Throwable $e) {
        $ec_categories = []; // e.g. before the category migration has been run
    }
}

// Announcement ticker under the header (shoppers only). Only true facts: payment and delivery
// rules from checkout, and live numbers of products and stores that are for sale.
$ec_ticker = [];
if ($ec_shopper && isset($pdo)) {
    try {
        require_once __DIR__ . '/store.php'; // for STORE_VISIBLE_SQL (same "for sale" rule as the shop)
        $ec_row = $pdo->query("SELECT COUNT(*) AS products, COUNT(DISTINCT p.supplier_id) AS stores
                               FROM products p JOIN users u ON u.id = p.supplier_id
                               WHERE " . STORE_VISIBLE_SQL)->fetch(PDO::FETCH_ASSOC);
        $ec_ticker[] = ['fa-money-bill-wave', 'Pay on delivery: no online payment needed'];
        $ec_ticker[] = ['fa-truck-fast', 'Free delivery on every order'];
        if ($ec_row && (int) $ec_row['products'] > 0) {
            $ec_ticker[] = ['fa-store', number_format((int) $ec_row['products']) . ' products from '
                . (int) $ec_row['stores'] . ' independent ' . ((int) $ec_row['stores'] === 1 ? 'store' : 'stores')];
        }
        if (count($ec_categories) > 1) {
            $ec_names = array_column(array_slice($ec_categories, 0, 3), 'name');
            $ec_ticker[] = ['fa-tags', count($ec_categories) . ' categories: ' . implode(', ', $ec_names) . (count($ec_categories) > 3 ? ' and more' : '')];
        }
        $ec_ticker[] = ['fa-rotate-left', 'Cancel for free while your order is pending'];
        $ec_ticker[] = ['fa-cart-shopping', 'One cart for every store'];
    } catch (Throwable $e) {
        $ec_ticker = [];
    }
}

$ec_role_meta = [
    'buyer'    => ['label' => 'Buyer',    'icon' => 'fa-shopping-bag', 'class' => 'role-buyer'],
    'supplier' => ['label' => 'Supplier', 'icon' => 'fa-store',        'class' => 'role-supplier'],
    'admin'    => ['label' => 'Admin',    'icon' => 'fa-shield-alt',   'class' => 'role-admin'],
    'guest'    => ['label' => 'Guest',    'icon' => 'fa-user',         'class' => 'role-guest'],
];
$ec_meta = $ec_role_meta[$ec_role] ?? $ec_role_meta['guest'];

$ec_nav_items = [];
if (!$ec_logged_in) {
    $ec_nav_items = [
        ['href' => 'index.php',        'label' => 'Storefront',    'icon' => 'fa-home'],
        ['href' => 'product-list.php', 'label' => 'Shop Products', 'icon' => 'fa-th-large'],
    ];
} elseif ($ec_role === 'buyer') {
    $ec_nav_items = [
        ['href' => 'index.php',           'label' => 'Storefront',    'icon' => 'fa-home'],
        ['href' => 'product-list.php',    'label' => 'Shop Products', 'icon' => 'fa-th-large'],
        ['href' => 'buyer-dashboard.php', 'label' => 'Dashboard',     'icon' => 'fa-tachometer-alt'],
        ['href' => 'wishlist.php',        'label' => 'Wishlist',      'icon' => 'fa-heart', 'badge' => $ec_wish_count, 'live' => 'wish'],
        ['href' => 'cart.php',            'label' => 'My Cart',       'icon' => 'fa-shopping-cart', 'badge' => $ec_cart_count, 'live' => 'cart'],
        ['href' => 'buyer-orders.php',    'label' => 'My Orders',     'icon' => 'fa-receipt'],
        ['href' => 'buyer-profile.php',   'label' => 'Profile',       'icon' => 'fa-user-cog'],
    ];
} elseif ($ec_role === 'supplier') {
    $ec_nav_items = [
        ['href' => 'index.php',              'label' => 'Home',        'icon' => 'fa-home'],
        ['href' => 'supplier-dashboard.php', 'label' => 'Seller Hub',  'icon' => 'fa-store'],
        ['href' => 'supplier-products.php',  'label' => 'My Products', 'icon' => 'fa-boxes'],
        ['href' => 'add-product.php',        'label' => 'Add Product',   'icon' => 'fa-plus-circle'],
        ['href' => 'supplier-orders.php',    'label' => 'Orders',        'icon' => 'fa-clipboard-list'],
        ['href' => 'supplier-analytics.php', 'label' => 'Analytics',     'icon' => 'fa-chart-line'],
        ['href' => 'supplier-profile.php',   'label' => 'Store Profile', 'icon' => 'fa-address-card'],
    ];
} elseif ($ec_role === 'admin') {
    // Stores waiting for review get a badge on "Sellers"
    $ec_pending_sellers = 0;
    try {
        if (!isset($pdo)) {
            require_once __DIR__ . '/../config/database.php';
        }
        if (isset($pdo)) {
            $ec_pending_sellers = (int) $pdo->query("SELECT COUNT(*) FROM supplier_profile sp JOIN users u ON u.id = sp.user_id
                                                     WHERE sp.approval_status = 'pending' AND u.role = 'supplier' AND u.status = 'active'")->fetchColumn();
        }
    } catch (Throwable $e) {
        $ec_pending_sellers = 0; // e.g. before database/phase4-admin.sql has been run
    }
    $ec_nav_items = [
        ['href' => 'admin-dashboard.php', 'label' => 'Dashboard', 'icon' => 'fa-tachometer-alt'],
        ['href' => 'admin-sellers.php',   'label' => 'Sellers',   'icon' => 'fa-store', 'badge' => $ec_pending_sellers],
        ['href' => 'manage-users.php',    'label' => 'Users',     'icon' => 'fa-users'],
        ['href' => 'manage-products.php', 'label' => 'Products',  'icon' => 'fa-boxes'],
        ['href' => 'admin-orders.php',    'label' => 'Orders',    'icon' => 'fa-shopping-bag'],
        ['href' => 'reports.php',         'label' => 'Reports',   'icon' => 'fa-file-alt'],
        ['href' => 'analytics.php',       'label' => 'Analytics', 'icon' => 'fa-chart-pie'],
        ['href' => 'admin-activity.php',  'label' => 'Activity',  'icon' => 'fa-history'],
        ['href' => 'admin-emails.php',    'label' => 'Emails',    'icon' => 'fa-envelope'],
    ];
}
?>
<?php if (!defined('EC_THEME_LOADED')): ?>
<link rel="stylesheet" href="css/ecommerce-theme.css?v=13">
<?php endif; ?>
<?php if (!defined('EC_FA_LOADED')): define('EC_FA_LOADED', true); ?>
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
<?php endif; ?>
<header class="ec-header<?php echo $ec_shopper ? ' has-subbar' : ''; ?>" data-ec-role="<?php echo htmlspecialchars($ec_role); ?>">
    <div class="ec-header-inner">
        <a href="index.php" class="ec-brand">
            <span class="ec-brand-mark"><i class="fas fa-shopping-bag"></i></span>
            <span class="ec-brand-text">
                <span class="ec-brand-name">ProStock</span>
                <span class="ec-brand-sub">Commerce &amp; Inventory</span>
            </span>
        </a>

        <?php if ($ec_role === 'buyer'): ?>
            <?php /* Cart icon for phones and tablets, where the menu is folded away (the "add to cart" animation flies here) */ ?>
            <a href="cart.php" class="ec-cart-quick" data-cart-target aria-label="My cart">
                <i class="fas fa-shopping-cart" aria-hidden="true"></i>
                <span class="ec-cart-badge" data-cart-count<?php echo $ec_cart_count > 0 ? '' : ' style="display:none"'; ?>><?php echo (int) $ec_cart_count; ?></span>
            </a>
        <?php endif; ?>
        <button type="button" class="ec-nav-toggle" onclick="document.getElementById('ecNavWrap').classList.toggle('open')" aria-label="Toggle navigation">
            <i class="fas fa-bars"></i> Menu
        </button>

        <div class="ec-nav-wrap" id="ecNavWrap">
            <nav class="ec-nav-links" aria-label="Main navigation">
                <?php foreach ($ec_nav_items as $item): ?>
                    <?php $is_active = ($ec_current_page === $item['href']); ?>
                    <a href="<?php echo htmlspecialchars($item['href']); ?>" class="ec-nav-link <?php echo $is_active ? 'active' : ''; ?>"<?php echo ($item['live'] ?? '') === 'cart' ? ' data-cart-target' : ''; ?>>
                        <i class="fas <?php echo htmlspecialchars($item['icon']); ?>"></i>
                        <span><?php echo htmlspecialchars($item['label']); ?></span>
                        <?php if (($item['live'] ?? '') === 'wish'): ?>
                            <?php /* always printed (hidden at 0) so the heart buttons can update the number */ ?>
                            <span class="ec-cart-badge" data-wish-count<?php echo $item['badge'] > 0 ? '' : ' style="display:none"'; ?>><?php echo (int) $item['badge']; ?></span>
                        <?php elseif (($item['live'] ?? '') === 'cart'): ?>
                            <?php /* always printed (hidden at 0) so "Add to cart" can update it without a reload */ ?>
                            <span class="ec-cart-badge" data-cart-count<?php echo $item['badge'] > 0 ? '' : ' style="display:none"'; ?>><?php echo (int) $item['badge']; ?></span>
                        <?php elseif (isset($item['badge']) && $item['badge'] > 0): ?>
                            <span class="ec-cart-badge"><?php echo (int) $item['badge']; ?></span>
                        <?php endif; ?>
                    </a>
                <?php endforeach; ?>
            </nav>

            <div class="ec-user-actions">
                <?php if ($ec_logged_in): ?>
                    <span class="ec-role-pill <?php echo htmlspecialchars($ec_meta['class']); ?>">
                        <i class="fas <?php echo htmlspecialchars($ec_meta['icon']); ?>"></i>
                        <span class="ec-role-tag"><?php echo htmlspecialchars($ec_meta['label']); ?></span>
                        <span>&middot; <?php echo htmlspecialchars($ec_username); ?></span>
                    </span>
                    <a href="logout.php" class="ec-btn-auth ec-btn-logout">
                        <i class="fas fa-sign-out-alt"></i> Logout
                    </a>
                <?php else: ?>
                    <a href="login.php" class="ec-btn-auth ec-btn-ghost">
                        <i class="fas fa-sign-in-alt"></i> Sign In
                    </a>
                    <a href="register.php" class="ec-btn-auth ec-btn-primary">
                        <i class="fas fa-user-plus"></i> Create Account
                    </a>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php if ($ec_shopper): ?>
        <div class="ec-subbar">
            <div class="ec-subbar-inner">
                <form class="ec-search" action="product-list.php" method="GET" role="search">
                    <i class="fas fa-search" aria-hidden="true"></i>
                    <input type="search" name="search" value="<?php echo htmlspecialchars($ec_search_value); ?>"
                           placeholder="Search products, categories and stores" aria-label="Search products" maxlength="100">
                    <button type="submit">Search</button>
                </form>
                <?php if ($ec_categories): ?>
                    <nav class="ec-cats" aria-label="Categories">
                        <?php foreach ($ec_categories as $ec_cat): ?>
                            <a href="product-list.php?category=<?php echo (int) $ec_cat['id']; ?>"
                               class="<?php echo ($ec_current_page === 'product-list.php' && $ec_active_category === (int) $ec_cat['id']) ? 'active' : ''; ?>"><?php echo htmlspecialchars($ec_cat['name']); ?></a>
                        <?php endforeach; ?>
                    </nav>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
    <?php if ($ec_ticker): ?>
        <?php /* Scrolling strip (CSS only). The second copy makes the loop seamless and is hidden from screen readers.
                 Stops on hover / focus, and stands still when the visitor prefers reduced motion. */ ?>
        <div class="ec-ticker" role="region" aria-label="Shopping on ProStock">
            <div class="ec-ticker-move">
                <?php for ($ec_copy = 0; $ec_copy < 2; $ec_copy++): ?>
                    <ul class="ec-ticker-list"<?php echo $ec_copy ? ' aria-hidden="true"' : ''; ?>>
                        <?php foreach ($ec_ticker as $ec_fact): ?>
                            <li><i class="fas <?php echo htmlspecialchars($ec_fact[0]); ?>" aria-hidden="true"></i> <?php echo htmlspecialchars($ec_fact[1]); ?></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endfor; ?>
            </div>
        </div>
    <?php endif; ?>
</header>
<?php if ($ec_role !== 'admin'): ?>
<?php require_once __DIR__ . '/csrf.php'; ?>
<script>
window.PROSTOCK_CHAT = <?php echo json_encode([
    'role' => $ec_role,
    'username' => $ec_username,
    'csrf' => csrf_token(),
], JSON_HEX_TAG | JSON_HEX_AMP); ?>;
</script>
<script src="js/site-animations.js?v=7" defer></script>
<script src="js/search-suggest.js?v=1" defer></script>
<script src="js/chatbot.js?v=3" defer></script>
<?php endif; ?>
