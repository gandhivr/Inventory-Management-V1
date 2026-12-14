<?php
// Home page.
// - GUESTS and BUYERS get the storefront: search, categories, new arrivals, best sellers,
//   low-price picks and the list of stores.
// - SUPPLIERS and ADMINS get their workspace shortcuts, as before.
session_start();
require_once 'config/database.php';
require_once 'includes/store.php';

$is_logged_in = isset($_SESSION['user_id']);
$user_role = $is_logged_in ? ($_SESSION['role'] ?? 'guest') : 'guest';
$viewer_id = $is_logged_in ? (int) $_SESSION['user_id'] : 0;
if (($_SESSION['role'] ?? '') === 'buyer') {
    store_wishlist_ids($pdo, $viewer_id); // filled hearts on saved products
}
$is_shopper = ($user_role === 'buyer' || $user_role === 'guest');

/**
 * Products for a home-page row. At most $per_store items come from one store, so one big seller
 * can't fill the whole row.
 */
function home_products(PDO $pdo, $extra_where, array $params, $limit, $per_store = 2, $order = 'p.created_at DESC, p.id DESC')
{
    try {
        $sql = "SELECT * FROM (
                    SELECT p.*, COALESCE(sp.company_name, u.username) AS store_name, c.name AS category_name,
                           ROW_NUMBER() OVER (PARTITION BY p.supplier_id ORDER BY $order) AS store_rank
                    FROM products p
                    JOIN users u ON u.id = p.supplier_id
                    LEFT JOIN supplier_profile sp ON sp.user_id = u.id
                    LEFT JOIN categories c ON c.id = p.category_id
                    WHERE " . STORE_VISIBLE_SQL . " AND p.stock_quantity > 0 $extra_where
                ) t
                WHERE store_rank <= " . (int) $per_store . "
                ORDER BY store_rank, created_at DESC, id DESC
                LIMIT " . (int) $limit;
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return [];
    }
}

if ($is_shopper) {
    $categories = store_categories($pdo);
    $footer_categories = $categories;
    $shop_categories = array_values(array_filter($categories, function ($c) {
        return (int) $c['product_count'] > 0;
    }));

    // Rows on the home page are sideways-scrolling rails, so they can hold more than one screen of cards
    $new_arrivals = home_products($pdo, '', [], 12);

    // "Continue browsing": products this shopper opened before (cookie, see includes/recent.php)
    require_once 'includes/recent.php';
    $recently_viewed = ($user_role === 'buyer' || $user_role === 'guest') ? recent_products($pdo, [], 12) : [];

    $budget_picks = home_products($pdo, 'AND p.price < 500', [], 12, 2, 'p.price DESC, p.id DESC');

    // Best sellers: products that appear in orders that were not cancelled
    $best_sellers = [];
    try {
        $stmt = $pdo->query(store_product_sql() . "
            JOIN (SELECT oi.product_id, SUM(oi.quantity) AS sold
                  FROM order_items oi JOIN orders o ON o.id = oi.order_id
                  WHERE o.status <> 'cancelled'
                  GROUP BY oi.product_id) s ON s.product_id = p.id
            WHERE " . STORE_VISIBLE_SQL . " AND p.stock_quantity > 0
            ORDER BY s.sold DESC, p.id DESC
            LIMIT 12");
        $best_sellers = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        $best_sellers = [];
    }

    // Stores with something for sale
    $stores = [];
    try {
        $stores = $pdo->query("
            SELECT u.id, COALESCE(sp.company_name, u.username) AS store_name, COUNT(*) AS cnt,
                   (SELECT c2.name FROM products p2 LEFT JOIN categories c2 ON c2.id = p2.category_id
                    WHERE p2.supplier_id = u.id AND COALESCE(p2.is_deleted, 0) = 0
                    GROUP BY c2.name ORDER BY COUNT(*) DESC LIMIT 1) AS main_category
            FROM products p
            JOIN users u ON u.id = p.supplier_id
            LEFT JOIN supplier_profile sp ON sp.user_id = u.id
            WHERE " . STORE_VISIBLE_SQL . "
            GROUP BY u.id, store_name
            ORDER BY cnt DESC, store_name
            LIMIT 8
        ")->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        $stores = [];
    }

    // For the store cards: up to 3 product photos per store (newest first) and the store's average rating
    if ($stores) {
        $ids = array_map('intval', array_column($stores, 'id'));
        $in = implode(',', $ids); // integers only, safe to inline
        $photos = $ratings = [];
        try {
            $rows = $pdo->query("
                SELECT p.supplier_id, p.image
                FROM products p
                JOIN users u ON u.id = p.supplier_id
                WHERE " . STORE_VISIBLE_SQL . " AND p.supplier_id IN ($in) AND p.image IS NOT NULL AND p.image <> ''
                ORDER BY p.id DESC
            ")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $r) {
                $sid = (int) $r['supplier_id'];
                if (count($photos[$sid] ?? []) >= 3) { continue; }
                $src = store_image($r['image'], true);
                if ($src) { $photos[$sid][] = $src; }
            }
            $rows = $pdo->query("
                SELECT p.supplier_id, ROUND(AVG(r.rating), 1) AS avg_rating, COUNT(*) AS review_count
                FROM product_reviews r
                JOIN products p ON p.id = r.product_id
                JOIN users u ON u.id = p.supplier_id
                WHERE " . STORE_VISIBLE_SQL . " AND p.supplier_id IN ($in)
                GROUP BY p.supplier_id
            ")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $r) { $ratings[(int) $r['supplier_id']] = $r; }
        } catch (PDOException $e) {
            // cards still show without photos or ratings
        }
        foreach ($stores as &$s) {
            $s['photos'] = $photos[(int) $s['id']] ?? [];
            $s['rating'] = $ratings[(int) $s['id']] ?? null;
        }
        unset($s);
    }

    // Real totals for the banner and trust strip (the store list above stops at 8)
    $total_products = $store_count = 0;
    try {
        $row = $pdo->query("SELECT COUNT(*) AS products, COUNT(DISTINCT p.supplier_id) AS stores
                            FROM products p JOIN users u ON u.id = p.supplier_id
                            WHERE " . STORE_VISIBLE_SQL)->fetch(PDO::FETCH_ASSOC);
        $total_products = (int) ($row['products'] ?? 0);
        $store_count = (int) ($row['stores'] ?? 0);
    } catch (PDOException $e) {
        $store_count = count($stores);
    }

    // Banner slides 2+: one per category that has stock (biggest first, at most 8), with real numbers
    // (products in stock, stores, lowest price) and the newest product photo from each.
    // No invented discounts or deadlines.
    $hero_slides = [];
    try {
        $cat_rows = $pdo->query("
            SELECT p.category_id, c.name, c.description, COUNT(*) AS cnt,
                   COUNT(DISTINCT p.supplier_id) AS stores, MIN(p.price) AS min_price
            FROM products p
            JOIN users u ON u.id = p.supplier_id
            JOIN categories c ON c.id = p.category_id
            WHERE " . STORE_VISIBLE_SQL . " AND p.stock_quantity > 0
            GROUP BY p.category_id, c.name, c.description
            ORDER BY cnt DESC, p.category_id
            LIMIT 8
        ")->fetchAll(PDO::FETCH_ASSOC);
        $feature_stmt = $pdo->prepare("
            SELECT p.id, p.name, p.price, p.image FROM products p
            JOIN users u ON u.id = p.supplier_id
            WHERE " . STORE_VISIBLE_SQL . " AND p.stock_quantity > 0 AND p.category_id = ?
              AND p.image IS NOT NULL AND p.image <> ''
            ORDER BY p.created_at DESC, p.id DESC
            LIMIT 6
        ");
        foreach ($cat_rows as $cr) {
            $feature_stmt->execute([(int) $cr['category_id']]);
            $cr['feature'] = null;
            foreach ($feature_stmt->fetchAll(PDO::FETCH_ASSOC) as $fp) {
                if (store_image($fp['image'], false) !== null) {
                    $cr['feature'] = $fp;
                    break;
                }
            }
            if ($cr['feature']) {
                $hero_slides[] = $cr;
            }
        }
    } catch (PDOException $e) {
        $hero_slides = [];
    }

    // Buyer summary for the welcome bar
    $cart_count = $order_count = 0;
    if ($user_role === 'buyer') {
        try {
            $stmt = $pdo->prepare('SELECT COALESCE(SUM(quantity), 0) FROM cart WHERE user_id = ?');
            $stmt->execute([$viewer_id]);
            $cart_count = (int) $stmt->fetchColumn();
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM orders WHERE user_id = ?');
            $stmt->execute([$viewer_id]);
            $order_count = (int) $stmt->fetchColumn();
        } catch (PDOException $e) {
            $cart_count = $order_count = 0;
        }
    }

    // Four product photos for the hero
    $hero_items = array_slice(array_values(array_filter($new_arrivals, function ($p) {
        return store_image($p['image']) !== null;
    })), 0, 4);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php if ($is_shopper): ?>
        <title>ProStock – Shop from independent stores in one cart</title>
        <meta name="description" content="Shop electronics, fashion, books, home, fitness and beauty products from independent sellers on ProStock.">
        <?php store_head_assets(); ?>
    <?php else: ?>
        <title>ProStock – <?php echo $user_role === 'admin' ? 'Admin' : 'Seller'; ?> home</title>
        <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
        <link rel="stylesheet" href="css/index.css?v=3">
    <?php endif; ?>
</head>
<body<?php echo $is_shopper ? ' class="st-page"' : ''; ?>>
    <?php if ($is_shopper): ?><a class="st-skip" href="#main">Skip to content</a><?php endif; ?>
    <?php include 'includes/navbar.php'; ?>

<?php if ($is_shopper): ?>
    <main id="main" class="st-main">
        <div class="st-container">
            <?php store_flash(); ?>

            <?php if ($user_role === 'buyer'): ?>
                <div class="st-welcome">
                    <div>
                        <h1>Welcome back, <?php echo store_e($_SESSION['username'] ?? ''); ?></h1>
                        <p>
                            <?php echo $cart_count > 0 ? $cart_count . ' item' . ($cart_count === 1 ? '' : 's') . ' in your cart' : 'Your cart is empty'; ?>
                            &middot; <?php echo $order_count; ?> order<?php echo $order_count === 1 ? '' : 's'; ?> so far
                        </p>
                    </div>
                    <div class="st-welcome-links">
                        <?php if ($cart_count > 0): ?>
                            <a href="cart.php" class="st-btn st-btn-primary"><i class="fas fa-cart-shopping"></i> Go to cart</a>
                        <?php endif; ?>
                        <a href="buyer-orders.php" class="st-btn st-btn-outline"><i class="fas fa-receipt"></i> My orders</a>
                    </div>
                </div>
            <?php endif; ?>

            <?php
            // Home banner: an auto-playing slider (js/store.js). Slide 1 is the welcome + search, the others are
            // the biggest categories. Without JavaScript only slide 1 shows, which has everything needed.
            $slide_total = 1 + count($hero_slides);
            ?>
            <section class="hs" data-slider aria-roledescription="carousel" aria-label="Featured in the shop">
                <div class="hs-track" data-slider-track>
                    <div class="hs-slide hs-tone-0 is-active" data-slide data-slide-name="Welcome" role="group" aria-roledescription="slide" aria-label="1 of <?php echo $slide_total; ?>">
                        <div class="hs-copy">
                            <span class="hs-kicker"><i class="fas fa-store" aria-hidden="true"></i> <?php echo $store_count; ?> stores &middot; <?php echo $total_products; ?> products</span>
                            <?php if ($user_role === 'buyer'): ?>
                                <h2 id="heroTitle" class="hs-title">Find something new today</h2>
                            <?php else: ?>
                                <h1 id="heroTitle" class="hs-title">Shop from independent stores in one cart</h1>
                            <?php endif; ?>
                            <p class="hs-text">Electronics, fashion, books, home, fitness and beauty. Stock is live, so what you see is what you can buy.</p>
                            <form action="product-list.php" method="GET" class="st-search" role="search">
                                <label for="heroSearch" class="st-sr">Search products</label>
                                <input type="search" id="heroSearch" name="search" placeholder="Search for headphones, kurtis, novels…" maxlength="100">
                                <button type="submit" class="st-btn st-btn-primary"><i class="fas fa-magnifying-glass" aria-hidden="true"></i> <span>Search</span></button>
                            </form>
                            <?php if ($shop_categories): ?>
                                <div class="st-hero-chips">
                                    <?php foreach (array_slice($shop_categories, 0, 5) as $c): ?>
                                        <a href="product-list.php?category=<?php echo (int) $c['id']; ?>"><?php echo store_e($c['name']); ?></a>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                        <?php if (count($hero_items) === 4): ?>
                            <div class="hs-visual hs-collage" aria-hidden="true">
                                <?php foreach ($hero_items as $i => $p): ?>
                                    <a href="product.php?id=<?php echo (int) $p['id']; ?>" tabindex="-1" data-img>
                                        <img src="<?php echo store_e(store_image($p['image'])); ?>" alt="" width="480" height="360" decoding="async" <?php echo $i < 2 ? 'fetchpriority="high"' : ''; ?>>
                                    </a>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>

                    <?php foreach ($hero_slides as $n => $hs):
                        $f = $hs['feature'];
                        $cat_url = 'product-list.php?category=' . (int) $hs['category_id'];
                        $desc = trim((string) $hs['description']); ?>
                        <div class="hs-slide hs-tone-<?php echo ($n % 8) + 1; ?>" data-slide data-slide-name="<?php echo store_e($hs['name']); ?>" role="group" aria-roledescription="slide" aria-label="<?php echo $n + 2; ?> of <?php echo $slide_total; ?>">
                            <div class="hs-copy">
                                <span class="hs-kicker"><i class="fas <?php echo store_category_icon($hs['name']); ?>" aria-hidden="true"></i> Shop by category</span>
                                <h2 class="hs-title"><?php echo store_e($hs['name']); ?></h2>
                                <p class="hs-text"><?php echo store_e($desc !== '' ? rtrim($desc, '.') . '.' : 'Browse ' . $hs['name'] . ' from independent sellers.'); ?></p>
                                <ul class="hs-facts">
                                    <li><strong><?php echo (int) $hs['cnt']; ?></strong> products in stock</li>
                                    <li>from <strong><?php echo (int) $hs['stores']; ?></strong> <?php echo (int) $hs['stores'] === 1 ? 'store' : 'stores'; ?></li>
                                    <li>prices from <strong><?php echo store_money($hs['min_price']); ?></strong></li>
                                </ul>
                                <div class="hs-cta">
                                    <a href="<?php echo $cat_url; ?>" class="st-btn st-btn-white st-btn-lg">Shop <?php echo store_e($hs['name']); ?> <i class="fas fa-arrow-right" aria-hidden="true"></i></a>
                                </div>
                            </div>
                            <a class="hs-visual hs-product" href="product.php?id=<?php echo (int) $f['id']; ?>" data-img>
                                <?php /* data-src: the photo is fetched only when this slide is next, so the first paint stays light */ ?>
                                <img data-src="<?php echo store_e(store_image($f['image'], false)); ?>" alt="" width="1000" height="750" decoding="async">
                                <span class="hs-tag"><span class="hs-tag-name"><?php echo store_e($f['name']); ?></span><span class="hs-tag-price"><?php echo store_money($f['price']); ?></span></span>
                            </a>
                        </div>
                    <?php endforeach; ?>
                </div>

                <?php if ($slide_total > 1): ?>
                    <div class="hs-controls">
                        <div class="hs-dots" role="group" aria-label="Choose a slide">
                            <?php for ($i = 0; $i < $slide_total; $i++): ?>
                                <button type="button" class="hs-dot<?php echo $i === 0 ? ' is-active' : ''; ?>" data-slide-dot="<?php echo $i; ?>"
                                        aria-label="Slide <?php echo $i + 1; ?>: <?php echo store_e($i === 0 ? 'Welcome' : $hero_slides[$i - 1]['name']); ?>"<?php echo $i === 0 ? ' aria-current="true"' : ''; ?>>
                                    <span class="hs-dot-bar"><span class="hs-dot-fill"></span></span>
                                </button>
                            <?php endfor; ?>
                        </div>
                        <div class="hs-buttons">
                            <button type="button" class="hs-btn" data-slide-prev aria-label="Previous slide"><i class="fas fa-chevron-left" aria-hidden="true"></i></button>
                            <button type="button" class="hs-btn" data-slide-toggle aria-label="Pause the slideshow" aria-pressed="false"><i class="fas fa-pause" aria-hidden="true"></i></button>
                            <button type="button" class="hs-btn" data-slide-next aria-label="Next slide"><i class="fas fa-chevron-right" aria-hidden="true"></i></button>
                        </div>
                    </div>
                    <p class="st-sr" aria-live="polite" data-slide-status></p>
                <?php endif; ?>
            </section>

            <div class="st-trust">
                <div><i class="fas fa-boxes-stacked"></i><span><strong>Live stock</strong>Updated by sellers and every order</span></div>
                <div><i class="fas fa-store"></i><span><strong><?php echo $store_count; ?> independent stores</strong>Each product shows who sells it</span></div>
                <div><i class="fas fa-cart-shopping"></i><span><strong>One cart</strong>Buy from several stores at once</span></div>
                <div><i class="fas fa-receipt"></i><span><strong>Order tracking</strong>Follow every order from your account</span></div>
            </div>

            <?php if ($shop_categories): ?>
                <section class="st-section" aria-labelledby="catTitle">
                    <div class="st-section-head">
                        <div>
                            <h2 id="catTitle">Shop by category</h2>
                        </div>
                        <a class="st-more" href="product-list.php">All products <i class="fas fa-arrow-right"></i></a>
                    </div>
                    <?php
                    // Balanced rows whatever the number of categories: at most 8 per row on a laptop
                    // (8 -> one row, 9 -> 5 + 4) and at most 4 per row on a tablet (8 -> 4 + 4)
                    $cat_n = max(1, count($shop_categories));
                    $cat_cols = (int) ceil($cat_n / ceil($cat_n / 8));
                    $cat_cols_md = (int) ceil($cat_n / ceil($cat_n / 4));
                    ?>
                    <div class="st-cats" style="--cat-cols: <?php echo $cat_cols; ?>; --cat-cols-md: <?php echo $cat_cols_md; ?>;">
                        <?php foreach ($shop_categories as $c): ?>
                            <a class="st-cat" href="product-list.php?category=<?php echo (int) $c['id']; ?>">
                                <span class="st-cat-icon <?php echo store_category_tone($c['id']); ?>"><i class="fas <?php echo store_category_icon($c['name']); ?>"></i></span>
                                <strong><?php echo store_e($c['name']); ?></strong>
                                <small><?php echo (int) $c['product_count']; ?> products</small>
                            </a>
                        <?php endforeach; ?>
                    </div>
                </section>
            <?php endif; ?>

            <?php if ($recently_viewed): ?>
                <section class="st-section" aria-labelledby="recentTitle">
                    <div class="st-section-head">
                        <div>
                            <h2 id="recentTitle">Continue browsing</h2>
                            <p>Products you looked at recently</p>
                        </div>
                        <div class="st-section-tools">
                            <?php store_rail_nav('railRecent', 'Continue browsing'); ?>
                        </div>
                    </div>
                    <?php store_product_rail('railRecent', 'Continue browsing', $recently_viewed, $user_role, $viewer_id, 'index.php'); ?>
                </section>
            <?php endif; ?>

            <?php if ($new_arrivals): ?>
                <section class="st-section" aria-labelledby="newTitle">
                    <div class="st-section-head">
                        <div>
                            <h2 id="newTitle">New arrivals</h2>
                            <p>The latest products from across the stores</p>
                        </div>
                        <div class="st-section-tools">
                            <a class="st-more" href="product-list.php?sort=newest">See all <i class="fas fa-arrow-right"></i></a>
                            <?php store_rail_nav('railNew', 'New arrivals'); ?>
                        </div>
                    </div>
                    <?php store_product_rail('railNew', 'New arrivals', $new_arrivals, $user_role, $viewer_id, 'index.php'); ?>
                </section>
            <?php else: ?>
                <div class="st-empty st-section">
                    <i class="fas fa-box-open"></i>
                    <h2>No products yet</h2>
                    <p>Sellers haven't listed anything yet. Please check back soon.</p>
                </div>
            <?php endif; ?>

            <?php if ($best_sellers): ?>
                <section class="st-section" aria-labelledby="bestTitle">
                    <div class="st-section-head">
                        <div>
                            <h2 id="bestTitle">Best sellers</h2>
                            <p>What other shoppers have ordered most</p>
                        </div>
                        <div class="st-section-tools">
                            <a class="st-more" href="product-list.php?sort=popular">See all <i class="fas fa-arrow-right"></i></a>
                            <?php store_rail_nav('railBest', 'Best sellers'); ?>
                        </div>
                    </div>
                    <?php store_product_rail('railBest', 'Best sellers', $best_sellers, $user_role, $viewer_id, 'index.php'); ?>
                </section>
            <?php endif; ?>

            <?php if ($budget_picks): ?>
                <section class="st-section" aria-labelledby="budgetTitle">
                    <div class="st-section-head">
                        <div>
                            <h2 id="budgetTitle">Under ₹500</h2>
                            <p>Useful things that don't cost much</p>
                        </div>
                        <div class="st-section-tools">
                            <a class="st-more" href="product-list.php?max_price=499&amp;sort=price_asc">See all <i class="fas fa-arrow-right"></i></a>
                            <?php store_rail_nav('railBudget', 'Under ₹500'); ?>
                        </div>
                    </div>
                    <?php store_product_rail('railBudget', 'Under ₹500', $budget_picks, $user_role, $viewer_id, 'index.php'); ?>
                </section>
            <?php endif; ?>

            <?php if ($stores): ?>
                <section class="st-section" id="stores" aria-labelledby="storesTitle">
                    <div class="st-section-head">
                        <div>
                            <h2 id="storesTitle">Shop by store</h2>
                            <p>Every product on ProStock is sold by one of these sellers</p>
                        </div>
                        <div class="st-section-tools">
                            <?php store_rail_nav('railStores', 'Stores'); ?>
                        </div>
                    </div>
                    <div class="st-rail st-rail--stores" id="railStores" data-rail role="group" aria-label="Stores">
                        <?php foreach ($stores as $s):
                            $tone = store_category_tone($s['id']);
                            $photos = $s['photos'];
                            $cnt = (int) $s['cnt'];
                            $rating = $s['rating'];
                        ?>
                            <a class="st-store" href="product-list.php?supplier=<?php echo (int) $s['id']; ?>">
                                <span class="st-store-photos <?php echo $tone; ?> n<?php echo count($photos); ?>" aria-hidden="true">
                                    <?php if (!$photos): ?>
                                        <i class="fas fa-store"></i>
                                    <?php endif; ?>
                                    <?php foreach ($photos as $src): ?>
                                        <img src="<?php echo store_e($src); ?>" alt="" loading="lazy" decoding="async">
                                    <?php endforeach; ?>
                                </span>
                                <span class="st-store-body">
                                    <span class="st-store-logo <?php echo $tone; ?>"><?php echo store_e(mb_strtoupper(mb_substr($s['store_name'], 0, 1))); ?></span>
                                    <strong><?php echo store_e($s['store_name']); ?></strong>
                                    <small><?php echo $cnt; ?> product<?php echo $cnt === 1 ? '' : 's'; ?><?php echo !empty($s['main_category']) ? ' &middot; ' . store_e($s['main_category']) : ''; ?></small>
                                    <span class="st-store-foot">
                                        <?php if ($rating): ?>
                                            <span class="st-store-rating"><i class="fas fa-star" aria-hidden="true"></i> <?php echo store_e($rating['avg_rating']); ?> <span>(<?php echo (int) $rating['review_count']; ?>)</span></span>
                                        <?php else: ?>
                                            <span class="st-store-new">New store</span>
                                        <?php endif; ?>
                                        <span class="st-store-go">Visit <i class="fas fa-arrow-right" aria-hidden="true"></i></span>
                                    </span>
                                </span>
                            </a>
                        <?php endforeach; ?>
                    </div>
                </section>
            <?php endif; ?>

            <?php if ($user_role === 'guest'): ?>
                <section class="st-sell" aria-labelledby="sellTitle">
                    <div>
                        <h2 id="sellTitle">Have something to sell?</h2>
                        <p>Open a free seller account, list your products with photos and stock, and manage orders, exports and sales reports from your Seller Hub.</p>
                    </div>
                    <div class="st-sell-actions">
                        <a href="register.php?role=supplier" class="st-btn st-btn-success st-btn-lg"><i class="fas fa-store"></i> Start selling</a>
                        <a href="register.php?role=buyer" class="st-btn st-btn-outline st-btn-lg">Create a shopper account</a>
                    </div>
                </section>
            <?php endif; ?>
        </div>
    </main>

    <?php include 'includes/footer.php'; ?>

<?php else: ?>
    <main>
        <div class="container">
            <?php if ($user_role === 'admin'): ?>
                <?php
                try {
                    $adm_users = (int) $pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
                    $adm_products = (int) $pdo->query("SELECT COUNT(*) FROM products WHERE COALESCE(is_deleted, 0) = 0")->fetchColumn();
                    $adm_orders = (int) $pdo->query("SELECT COUNT(*) FROM orders")->fetchColumn();
                    $adm_pending = (int) $pdo->query("SELECT COUNT(*) FROM orders WHERE status = 'pending'")->fetchColumn();
                } catch (PDOException $e) {
                    $adm_users = $adm_products = $adm_orders = $adm_pending = 0;
                }
                ?>
                <div class="buyer-welcome">
                    <div class="welcome-content">
                        <h2><i class="fas fa-shield-alt text-warning"></i> Admin Control Center</h2>
                        <p>Welcome back, <?php echo htmlspecialchars($_SESSION['username']); ?>. Monitor users, inventory, orders, and platform analytics.</p>
                    </div>
                    <div class="quick-stats">
                        <div class="stat-item">
                            <div class="stat-icon">👥</div>
                            <div>
                                <div class="stat-value"><?php echo number_format($adm_users); ?></div>
                                <div class="stat-label">Total Users</div>
                            </div>
                        </div>
                        <div class="stat-item">
                            <div class="stat-icon">📦</div>
                            <div>
                                <div class="stat-value"><?php echo number_format($adm_products); ?></div>
                                <div class="stat-label">Catalog Products</div>
                            </div>
                        </div>
                        <div class="stat-item">
                            <div class="stat-icon">🛒</div>
                            <div>
                                <div class="stat-value"><?php echo number_format($adm_orders); ?></div>
                                <div class="stat-label"><?php echo $adm_pending; ?> Pending Orders</div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="dashboard-actions">
                    <a href="admin-dashboard.php" class="action-card primary">
                        <div class="action-icon"><i class="fas fa-tachometer-alt"></i></div>
                        <div class="action-content">
                            <h3>Admin Dashboard</h3>
                            <p>Real-time system KPIs, revenue metrics, and recent platform activity.</p>
                        </div>
                    </a>
                    <a href="manage-users.php" class="action-card">
                        <div class="action-icon"><i class="fas fa-users-cog"></i></div>
                        <div class="action-content">
                            <h3>Manage Users</h3>
                            <p>Administer buyers, suppliers, and role-based account permissions.</p>
                        </div>
                    </a>
                    <a href="manage-products.php" class="action-card">
                        <div class="action-icon"><i class="fas fa-boxes"></i></div>
                        <div class="action-content">
                            <h3>Manage Products</h3>
                            <p>Oversee the full marketplace catalog, pricing, and stock levels.</p>
                        </div>
                    </a>
                    <a href="admin-orders.php" class="action-card">
                        <div class="action-icon"><i class="fas fa-shopping-bag"></i></div>
                        <div class="action-content">
                            <h3>Manage Orders</h3>
                            <p>Review customer orders, update fulfillment statuses, and edit details.</p>
                        </div>
                    </a>
                    <a href="analytics.php" class="action-card">
                        <div class="action-icon"><i class="fas fa-chart-pie"></i></div>
                        <div class="action-content">
                            <h3>Platform Analytics</h3>
                            <p>Visual revenue trends, supplier performance, and buyer metrics.</p>
                        </div>
                    </a>
                    <a href="reports.php" class="action-card">
                        <div class="action-icon"><i class="fas fa-file-export"></i></div>
                        <div class="action-content">
                            <h3>Reports &amp; Exports</h3>
                            <p>Generate and download CSV, Excel, and PDF business reports.</p>
                        </div>
                    </a>
                    <a href="product-list.php" class="action-card">
                        <div class="action-icon"><i class="fas fa-store"></i></div>
                        <div class="action-content">
                            <h3>View the Shop</h3>
                            <p>Browse the marketplace the way shoppers see it, with filters and categories.</p>
                        </div>
                    </a>
                </div>

            <?php else: /* supplier */ ?>
                <?php
                try {
                    $s_stmt = $pdo->prepare("SELECT COUNT(*) FROM products WHERE supplier_id = ? AND COALESCE(is_deleted, 0) = 0");
                    $s_stmt->execute([$_SESSION['user_id']]);
                    $sup_products = (int) $s_stmt->fetchColumn();

                    $s_stmt = $pdo->prepare("SELECT COUNT(*) FROM products WHERE supplier_id = ? AND COALESCE(is_deleted, 0) = 0 AND stock_quantity < 10");
                    $s_stmt->execute([$_SESSION['user_id']]);
                    $sup_low = (int) $s_stmt->fetchColumn();

                    $s_stmt = $pdo->prepare("SELECT COUNT(DISTINCT oi.order_id) FROM order_items oi JOIN products p ON oi.product_id = p.id WHERE p.supplier_id = ?");
                    $s_stmt->execute([$_SESSION['user_id']]);
                    $sup_orders = (int) $s_stmt->fetchColumn();
                } catch (PDOException $e) {
                    $sup_products = $sup_low = $sup_orders = 0;
                }
                ?>
                <?php if (isset($_GET['success']) && is_string($_GET['success'])): ?>
                    <div role="status" style="background:#ecfdf5;border:1px solid #a7f3d0;color:#065f46;padding:.8rem 1rem;border-radius:12px;margin-bottom:1rem;font-weight:500;">
                        <i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($_GET['success']); ?>
                    </div>
                <?php endif; ?>
                <div class="buyer-welcome">
                    <div class="welcome-content">
                        <h2><i class="fas fa-store text-primary"></i> Supplier Seller Hub</h2>
                        <p>Welcome back, <?php echo htmlspecialchars($_SESSION['username']); ?>. Manage your product listings, stock levels, and customer orders.</p>
                    </div>
                    <div class="quick-stats">
                        <div class="stat-item">
                            <div class="stat-icon">📦</div>
                            <div>
                                <div class="stat-value"><?php echo number_format($sup_products); ?></div>
                                <div class="stat-label">My Products</div>
                            </div>
                        </div>
                        <div class="stat-item">
                            <div class="stat-icon">⚠️</div>
                            <div>
                                <div class="stat-value"><?php echo number_format($sup_low); ?></div>
                                <div class="stat-label">Low Stock Alerts</div>
                            </div>
                        </div>
                        <div class="stat-item">
                            <div class="stat-icon">📋</div>
                            <div>
                                <div class="stat-value"><?php echo number_format($sup_orders); ?></div>
                                <div class="stat-label">Orders Received</div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="dashboard-actions">
                    <a href="supplier-dashboard.php" class="action-card primary">
                        <div class="action-icon"><i class="fas fa-store"></i></div>
                        <div class="action-content">
                            <h3>Seller Dashboard</h3>
                            <p>Track revenue, stock alerts, and your latest incoming orders.</p>
                        </div>
                    </a>
                    <a href="add-product.php" class="action-card">
                        <div class="action-icon"><i class="fas fa-plus-circle"></i></div>
                        <div class="action-content">
                            <h3>Add New Product</h3>
                            <p>Publish a new item with pricing, photos, category and stock quantity.</p>
                        </div>
                    </a>
                    <a href="product-list.php" class="action-card">
                        <div class="action-icon"><i class="fas fa-boxes"></i></div>
                        <div class="action-content">
                            <h3>My Products</h3>
                            <p>Edit pricing, update stock levels, or export your catalog.</p>
                        </div>
                    </a>
                    <a href="supplier-orders.php" class="action-card">
                        <div class="action-icon"><i class="fas fa-clipboard-list"></i></div>
                        <div class="action-content">
                            <h3>Orders &amp; Fulfillment</h3>
                            <p>View buyer orders containing your products and export reports.</p>
                        </div>
                    </a>
                    <a href="supplier-analytics.php" class="action-card">
                        <div class="action-icon"><i class="fas fa-chart-line"></i></div>
                        <div class="action-content">
                            <h3>Sales Analytics</h3>
                            <p>Monitor top-selling items and revenue over custom date ranges.</p>
                        </div>
                    </a>
                </div>
            <?php endif; ?>
        </div>
    </main>
<?php endif; ?>
</body>
</html>
