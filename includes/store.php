<?php
/**
 * Storefront helpers
 * ------------------
 * Shared by the home page, the shop page, the product page and the cart actions, so every page
 * shows products, prices, stock and images the same way.
 */
require_once __DIR__ . '/thumbnail.php';
require_once __DIR__ . '/csrf.php';

if (!defined('STORE_PAGE_SIZE')) {
    define('STORE_PAGE_SIZE', 12); // products per page on the shop page (fits 4, 3 and 2 columns)
}

/**
 * A product is for sale only when it is not deleted, not hidden by an admin,
 * its seller's account is active and the seller's store is approved
 * (a seller without a profile row is an old account and counts as approved).
 * Needs the aliases p (products) and u (the seller in users); used with store_product_sql().
 */
if (!defined('STORE_VISIBLE_SQL')) {
    define('STORE_VISIBLE_SQL', "COALESCE(p.is_deleted, 0) = 0 AND COALESCE(p.is_hidden, 0) = 0 AND u.status = 'active'"
        . " AND NOT EXISTS (SELECT 1 FROM supplier_profile sp_ok WHERE sp_ok.user_id = p.supplier_id AND sp_ok.approval_status <> 'approved')");
}

/** HTML-escape a value for output. */
function store_e($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

/** Rupee price: ₹1,299 for whole amounts, ₹249.50 otherwise. */
function store_money($amount)
{
    $amount = (float) $amount;
    return '₹' . (floor($amount) == $amount ? number_format($amount, 0) : number_format($amount, 2));
}

/**
 * SELECT ... FROM ... part used for every product listing
 * (product + store name + category name + average star rating and number of reviews).
 */
function store_product_sql()
{
    return "SELECT p.*, COALESCE(sp.company_name, u.username) AS store_name,
                   c.name AS category_name,
                   (SELECT ROUND(AVG(r.rating), 1) FROM product_reviews r WHERE r.product_id = p.id) AS avg_rating,
                   (SELECT COUNT(*) FROM product_reviews r WHERE r.product_id = p.id) AS review_count
            FROM products p
            JOIN users u ON u.id = p.supplier_id
            LEFT JOIN supplier_profile sp ON sp.user_id = u.id
            LEFT JOIN categories c ON c.id = p.category_id";
}

/** All categories with the number of products for sale in each. */
function store_categories(PDO $pdo)
{
    try {
        return $pdo->query("
            SELECT c.id, c.name, c.description,
                   (SELECT COUNT(*) FROM products p JOIN users u ON u.id = p.supplier_id
                    WHERE p.category_id = c.id AND " . STORE_VISIBLE_SQL . ") AS product_count
            FROM categories c
            ORDER BY c.id
        ")->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return []; // e.g. the category migration has not been run yet
    }
}

/** The category id from a form when that category exists, otherwise null (product stays uncategorised). */
function store_valid_category(PDO $pdo, $value)
{
    $id = is_scalar($value) ? (int) $value : 0;
    if ($id <= 0) {
        return null;
    }
    try {
        $stmt = $pdo->prepare('SELECT id FROM categories WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetchColumn() ? $id : null;
    } catch (PDOException $e) {
        return null;
    }
}

/** <option> tags for a category <select>, with $selected chosen. */
function store_category_options(PDO $pdo, $selected = null)
{
    $html = '';
    foreach (store_categories($pdo) as $c) {
        $html .= '<option value="' . (int) $c['id'] . '"' . ((int) $selected === (int) $c['id'] ? ' selected' : '') . '>'
            . store_e($c['name']) . '</option>';
    }
    return $html;
}

/** Font Awesome icon for a category name. */
function store_category_icon($name)
{
    $map = [
        'electronic' => 'fa-headphones', 'fashion' => 'fa-shirt', 'cloth' => 'fa-shirt',
        'book' => 'fa-book-open', 'home' => 'fa-couch', 'sport' => 'fa-dumbbell',
        'food' => 'fa-apple-whole', 'beauty' => 'fa-spa', 'health' => 'fa-spa', 'auto' => 'fa-car',
    ];
    $n = strtolower((string) $name);
    foreach ($map as $key => $icon) {
        if (strpos($n, $key) !== false) {
            return $icon;
        }
    }
    return 'fa-tag';
}

/** Colour class (tone-1 ... tone-8) for a category, so each category keeps its own colour. */
function store_category_tone($id)
{
    return 'tone-' . ((max(1, (int) $id) - 1) % 8 + 1);
}

/**
 * URL of a product image. Cards use the small thumbnail when it exists ($thumb = true);
 * the product page uses the full photo. Returns null when there is no usable image.
 */
function store_image($image, $thumb = true)
{
    if (empty($image)) {
        return null;
    }
    $root = __DIR__ . '/../';
    if ($thumb) {
        $t = ps_thumb_path($image);
        if (is_file($root . $t)) {
            return $t;
        }
    }
    return is_file($root . $image) ? $image : null;
}

/** Stock badge: ['cls' => in|low|out, 'label' => text]. */
function store_stock($qty)
{
    $qty = (int) $qty;
    if ($qty <= 0) {
        return ['cls' => 'out', 'label' => 'Out of stock'];
    }
    if ($qty < 10) {
        return ['cls' => 'low', 'label' => "Only $qty left"];
    }
    return ['cls' => 'in', 'label' => 'In stock'];
}

/**
 * Accept a "return to this page" value only when it is one of our own shop pages
 * (prevents open redirects and header injection). Returns null when it is not allowed.
 */
function store_safe_return($url)
{
    if (!is_string($url) || $url === '') {
        return null;
    }
    if (preg_match('~^(index|product-list|product|cart|wishlist|buyer-dashboard)\.php(\?[A-Za-z0-9_\-.%=&+]*)?(#[A-Za-z0-9_\-]+)?$~', $url)) {
        return $url;
    }
    return null;
}

/** Add or replace one query-string parameter on a local URL such as product-list.php?page=2. */
function store_url_with($url, $key, $value)
{
    $fragment = '';
    if (($hash = strpos($url, '#')) !== false) {
        $fragment = substr($url, $hash); // keep "#reviews" at the very end
        $url = substr($url, 0, $hash);
    }
    $parts = explode('?', $url, 2);
    $query = [];
    if (isset($parts[1])) {
        parse_str($parts[1], $query);
    }
    $query[$key] = $value;
    return $parts[0] . '?' . http_build_query($query) . $fragment;
}

/** The current page URL (file name + query) so forms can send the shopper back here. */
function store_current_url()
{
    $page = basename($_SERVER['PHP_SELF'] ?? 'index.php');
    $query = $_GET;
    unset($query['added'], $query['success'], $query['error']);
    return $page . ($query ? '?' . http_build_query($query) : '');
}

/**
 * Put a product in a buyer's cart, checking that it is for sale and that the cart never holds
 * more than the stock. Returns [true|false, message for the shopper].
 */
function store_add_to_cart(PDO $pdo, $user_id, $product_id, $quantity)
{
    $quantity = max(1, min(99, (int) $quantity));
    $stmt = $pdo->prepare("SELECT p.id, p.name, p.stock_quantity FROM products p
                           JOIN users u ON u.id = p.supplier_id
                           WHERE p.id = ? AND " . STORE_VISIBLE_SQL);
    $stmt->execute([(int) $product_id]);
    $product = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$product) {
        return [false, 'Sorry, this product is no longer available.'];
    }
    $stock = (int) $product['stock_quantity'];
    if ($stock <= 0) {
        return [false, 'Sorry, ' . $product['name'] . ' is out of stock.'];
    }

    $stmt = $pdo->prepare("SELECT id, quantity FROM cart WHERE user_id = ? AND product_id = ?");
    $stmt->execute([(int) $user_id, (int) $product_id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $in_cart = $row ? (int) $row['quantity'] : 0;

    if ($in_cart + $quantity > $stock) {
        $msg = "Only $stock of " . $product['name'] . ' in stock';
        return [false, $in_cart > 0 ? "$msg, and $in_cart already in your cart." : "$msg."];
    }

    if ($row) {
        $pdo->prepare("UPDATE cart SET quantity = ? WHERE id = ?")->execute([$in_cart + $quantity, $row['id']]);
    } else {
        $pdo->prepare("INSERT INTO cart (user_id, product_id, quantity) VALUES (?, ?, ?)")
            ->execute([(int) $user_id, (int) $product_id, $quantity]);
    }
    return [true, $product['name'] . ' added to your cart.'];
}

/**
 * After a guest clicked "Add to cart" and then signed in or registered: add the remembered item.
 * Returns [ok, message] when there was an item for a buyer, otherwise null.
 * Sellers and admins can't have a cart, so for them the item is simply forgotten.
 */
function store_take_pending_cart(PDO $pdo)
{
    if (empty($_SESSION['pending_cart']) || !is_array($_SESSION['pending_cart'])) {
        unset($_SESSION['pending_cart']);
        return null;
    }
    $pending = $_SESSION['pending_cart'];
    unset($_SESSION['pending_cart']);
    if (($_SESSION['role'] ?? '') !== 'buyer' || empty($_SESSION['user_id'])) {
        return null;
    }
    try {
        return store_add_to_cart($pdo, (int) $_SESSION['user_id'], (int) ($pending['product_id'] ?? 0), (int) ($pending['quantity'] ?? 1));
    } catch (PDOException $e) {
        error_log('Pending cart failed: ' . $e->getMessage());
        return [false, 'We could not add the item to your cart. Please try again.'];
    }
}

/**
 * Success / error / "added to cart" messages passed in the URL.
 * Without JavaScript they show as boxes at the top of the page. With JavaScript (html.st-js) the same
 * markup becomes toasts in the corner: js/store.js hides success messages after a few seconds,
 * error messages stay until the shopper closes them.
 */
function store_flash()
{
    $items = [];
    if (isset($_GET['added'])) {
        $items[] = ['success', 'Added to your cart.', ['cart.php', 'View cart']];
    }
    if (isset($_GET['success']) && is_string($_GET['success'])) {
        $items[] = ['success', $_GET['success'], null];
    }
    if (isset($_GET['error']) && is_string($_GET['error'])) {
        $items[] = ['error', $_GET['error'], null];
    }
    if (!$items) {
        return;
    }
    echo '<div class="st-flash" data-flash-stack>';
    foreach ($items as $item) {
        [$type, $text, $link] = $item;
        $is_error = ($type === 'error');
        echo '<div class="st-alert st-alert-' . $type . '" role="' . ($is_error ? 'alert' : 'status') . '" data-flash="' . $type . '">'
            . '<i class="fas ' . ($is_error ? 'fa-circle-exclamation' : 'fa-circle-check') . '" aria-hidden="true"></i>'
            . '<span class="st-alert-text">' . store_e($text) . '</span>'
            . ($link ? '<a href="' . store_e($link[0]) . '" class="st-alert-link">' . store_e($link[1]) . ' <i class="fas fa-arrow-right" aria-hidden="true"></i></a>' : '')
            . '<button type="button" class="st-alert-close" data-flash-close aria-label="Dismiss message"><i class="fas fa-xmark" aria-hidden="true"></i></button>'
            . '</div>';
    }
    echo '</div>';
}

/**
 * Product ids on the signed-in buyer's wishlist, as a set (id => true).
 * Call once with $pdo and the buyer id near the top of a page; product cards then call it
 * without arguments to know whether to show a filled heart.
 */
function store_wishlist_ids(?PDO $pdo = null, $user_id = 0)
{
    static $ids = [];
    if ($pdo !== null) {
        $ids = [];
        if ((int) $user_id > 0) {
            try {
                $stmt = $pdo->prepare('SELECT product_id FROM wishlist WHERE user_id = ?');
                $stmt->execute([(int) $user_id]);
                foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $pid) {
                    $ids[(int) $pid] = true;
                }
            } catch (PDOException $e) {
                $ids = []; // wishlist table missing: the Phase 2 migration has not been run yet
            }
        }
    }
    return $ids;
}

/**
 * Star rating as HTML: five stars (full, half, empty) for $avg out of 5.
 * $count adds "(12)" after the stars; pass null to leave it out.
 */
function store_stars($avg, $count = null, $class = '')
{
    $avg = max(0, min(5, (float) $avg));
    $html = '<span class="st-stars ' . $class . '" title="' . number_format($avg, 1) . ' out of 5">'
        . '<span class="st-sr">Rated ' . number_format($avg, 1) . ' out of 5</span>';
    for ($i = 1; $i <= 5; $i++) {
        if ($avg >= $i - 0.25) {
            $icon = 'fas fa-star';
        } elseif ($avg >= $i - 0.75) {
            $icon = 'fas fa-star-half-stroke';
        } else {
            $icon = 'far fa-star';
        }
        $html .= '<i class="' . $icon . '" aria-hidden="true"></i>';
    }
    if ($count !== null) {
        $html .= '<span class="st-stars-count">(' . (int) $count . '<span class="st-sr"> reviews</span>)</span>';
    }
    return $html . '</span>';
}

/** Heart button that saves / removes a product from the wishlist (buyers; guests are asked to sign in). */
function store_wish_button($product_id, $return_url, $class = 'pcard-wish', $with_text = false)
{
    $saved = isset(store_wishlist_ids()[(int) $product_id]);
    $label = $saved ? 'Remove from wishlist' : 'Save to wishlist';
    ?>
    <form action="wishlist-toggle.php" method="POST" class="<?php echo $class; ?>-form" data-wish>
        <?php echo csrf_field(); ?>
        <input type="hidden" name="product_id" value="<?php echo (int) $product_id; ?>">
        <input type="hidden" name="return" value="<?php echo store_e($return_url); ?>">
        <button type="submit" class="<?php echo $class . ($saved ? ' is-saved' : ''); ?>" aria-pressed="<?php echo $saved ? 'true' : 'false'; ?>"
                aria-label="<?php echo $label; ?>" title="<?php echo $label; ?>">
            <i class="<?php echo $saved ? 'fas' : 'far'; ?> fa-heart" aria-hidden="true"></i>
            <?php if ($with_text): ?><span data-wish-text><?php echo $saved ? 'Saved' : 'Save'; ?></span><?php endif; ?>
        </button>
    </form>
    <?php
}

/**
 * One product card.
 * $role decides the buttons: buyers and guests get "Add" (guests are asked to sign in and the item
 * is added right after) and a wishlist heart, the owning supplier gets Edit/Delete, admins get Edit/Manage.
 */
function store_product_card(array $p, $role, $viewer_id, $return_url)
{
    $id = (int) $p['id'];
    $img = store_image($p['image'] ?? null, true);
    $stock = store_stock($p['stock_quantity'] ?? 0);
    $url = 'product.php?id=' . $id;
    $name = store_e($p['name']);
    $shopper = ($role === 'buyer' || $role === 'guest');
    ?>
    <article class="pcard">
        <div class="pcard-mediawrap">
            <a class="pcard-media" href="<?php echo $url; ?>" tabindex="-1" aria-hidden="true"<?php echo $img ? ' data-img' : ''; ?>>
                <?php if ($img): ?>
                    <img src="<?php echo store_e($img); ?>" alt="" loading="lazy" decoding="async" width="480" height="360">
                <?php else: ?>
                    <span class="pcard-noimg"><i class="fas fa-box-open"></i></span>
                <?php endif; ?>
                <?php if ($stock['cls'] !== 'in'): ?>
                    <span class="pcard-badge <?php echo $stock['cls']; ?>"><?php echo store_e($stock['label']); ?></span>
                <?php endif; ?>
            </a>
        </div>
        <?php if ($shopper) { store_wish_button($id, $return_url); } ?>
        <div class="pcard-body">
            <?php if (!empty($p['category_name'])): ?>
                <span class="pcard-cat"><?php echo store_e($p['category_name']); ?></span>
            <?php endif; ?>
            <h3 class="pcard-title"><a href="<?php echo $url; ?>"><?php echo $name; ?></a></h3>
            <span class="pcard-store"><i class="fas fa-store"></i> <?php echo store_e($p['store_name'] ?? 'ProStock seller'); ?></span>
            <?php if (!empty($p['review_count'])): ?>
                <span class="pcard-rating"><?php echo store_stars($p['avg_rating'], $p['review_count']); ?></span>
            <?php endif; ?>
            <div class="pcard-bottom">
                <span class="pcard-price"><?php echo store_money($p['price']); ?></span>
                <?php if ($shopper && $stock['cls'] === 'out'): ?>
                    <span class="pcard-soldout">Sold out</span>
                <?php elseif ($shopper): ?>
                    <?php /* Always-visible "Add" button next to the price. js/store.js sends it with fetch()
                             (spinner, "Added", photo flies to the cart); without JavaScript it is a normal form post. */ ?>
                    <form action="add-to-cart.php" method="POST" class="pcard-form" data-add-to-cart>
                        <?php echo csrf_field(); ?>
                        <input type="hidden" name="product_id" value="<?php echo $id; ?>">
                        <input type="hidden" name="quantity" value="1">
                        <input type="hidden" name="return" value="<?php echo store_e($return_url); ?>">
                        <button type="submit" class="pcard-add" aria-label="Add <?php echo $name; ?> to cart">
                            <i class="fas fa-cart-plus" aria-hidden="true"></i><span class="pcard-add-text">Add</span>
                        </button>
                    </form>
                <?php endif; ?>
            </div>
            <?php if ($role === 'supplier' && (int) ($p['supplier_id'] ?? 0) === (int) $viewer_id): ?>
                <div class="pcard-manage">
                    <span class="pcard-stockline"><?php echo (int) $p['stock_quantity']; ?> in stock</span>
                    <a href="update-product.php?id=<?php echo $id; ?>" class="st-btn st-btn-sm st-btn-outline"><i class="fas fa-pen"></i> Edit</a>
                    <form method="POST" action="delete-product.php" style="display:contents"
                          onsubmit="return confirm('Remove this product from your shop? An admin can restore it later.');">
                        <?php echo csrf_field(); ?>
                        <input type="hidden" name="id" value="<?php echo $id; ?>">
                        <button type="submit" class="st-btn st-btn-sm st-btn-danger"><i class="fas fa-trash"></i> Delete</button>
                    </form>
                </div>
            <?php elseif ($role === 'admin'): ?>
                <div class="pcard-manage">
                    <span class="pcard-stockline"><?php echo (int) $p['stock_quantity']; ?> in stock</span>
                    <a href="update-product.php?id=<?php echo $id; ?>" class="st-btn st-btn-sm st-btn-outline"><i class="fas fa-pen"></i> Edit</a>
                    <a href="manage-products.php" class="st-btn st-btn-sm st-btn-ghost"><i class="fas fa-sliders"></i> Manage</a>
                </div>
            <?php endif; ?>
        </div>
    </article>
    <?php
}

/**
 * Previous / next buttons for a product rail (see store_product_rail()). Shown only when JavaScript runs.
 * $rail_id is the id of the rail, $label its name for screen readers ("New arrivals").
 */
function store_rail_nav($rail_id, $label)
{
    $rail_id = store_e($rail_id);
    $label = store_e($label);
    ?>
    <div class="st-rail-nav" data-rail-nav="<?php echo $rail_id; ?>">
        <button type="button" class="st-rail-btn" data-rail-prev aria-controls="<?php echo $rail_id; ?>" aria-label="Scroll <?php echo $label; ?> back">
            <i class="fas fa-chevron-left" aria-hidden="true"></i>
        </button>
        <button type="button" class="st-rail-btn" data-rail-next aria-controls="<?php echo $rail_id; ?>" aria-label="Scroll <?php echo $label; ?> forward">
            <i class="fas fa-chevron-right" aria-hidden="true"></i>
        </button>
    </div>
    <?php
}

/**
 * A horizontal row of product cards that scrolls sideways (scroll-snap): swipe on touch screens,
 * arrow buttons from store_rail_nav() with a mouse. Without JavaScript it is still a scrollable row.
 */
function store_product_rail($rail_id, $label, array $products, $role, $viewer_id, $return_url)
{
    ?>
    <div class="st-rail" id="<?php echo store_e($rail_id); ?>" data-rail role="group" aria-label="<?php echo store_e($label); ?>">
        <?php foreach ($products as $p) { store_product_card($p, $role, $viewer_id, $return_url); } ?>
    </div>
    <?php
}

/** Shared <head> tags for storefront pages (fonts, icons, styles). */
function store_head_assets()
{
    ?>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="preconnect" href="https://cdnjs.cloudflare.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <?php /* Tiny inline flag (no extra request): CSS can style JS-only parts (toasts, filter drawer, image fade)
             before the deferred scripts run, so nothing jumps when they start. */ ?>
    <script>document.documentElement.classList.add('st-js');</script>
    <link rel="stylesheet" href="css/ecommerce-theme.css?v=10">
    <link rel="stylesheet" href="css/store.css?v=10">
    <link rel="stylesheet" href="css/store-buyer.css?v=5">
    <script src="js/store.js?v=7" defer></script>
    <script src="js/store-buyer.js?v=3" defer></script>
    <?php
    if (!defined('EC_FA_LOADED')) {
        define('EC_FA_LOADED', true); // the navbar must not load Font Awesome a second time
    }
    if (!defined('EC_THEME_LOADED')) {
        define('EC_THEME_LOADED', true); // ...nor the navbar theme (it is already in <head>)
    }
}
