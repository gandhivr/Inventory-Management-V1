<?php
// Shop page, shared by every role:
// - BUYERS and GUESTS: browse products that are for sale, filter by category / store / price / stock,
//   sort, page through results and add to cart (guests sign in first, the item is kept for them)
// - SUPPLIERS: their own products with Edit / Delete, CSV / PDF export and "Add product"
// - ADMINS: every product that is not deleted, with Edit / Manage
session_start();
require_once 'config/database.php';
require_once 'includes/store.php';

$is_logged_in = isset($_SESSION['user_id']);
$role = $is_logged_in ? ($_SESSION['role'] ?? 'guest') : 'guest';
$viewer_id = $is_logged_in ? (int) $_SESSION['user_id'] : 0;
if (($_SESSION['role'] ?? '') === 'buyer') {
    store_wishlist_ids($pdo, $viewer_id); // filled hearts on saved products
}
$is_shopper = ($role === 'buyer' || $role === 'guest');

/** A text value from the query string (ignores arrays and other tricks). */
function shop_param($key)
{
    return (isset($_GET[$key]) && is_string($_GET[$key])) ? trim($_GET[$key]) : '';
}

/** A price from the query string, or null when empty / not a number. */
function shop_price($key)
{
    $v = shop_param($key);
    return ($v !== '' && is_numeric($v) && (float) $v >= 0) ? round((float) $v, 2) : null;
}

$search = mb_substr(shop_param('search'), 0, 100);
$supplier_filter = $role === 'supplier' ? 0 : max(0, (int) shop_param('supplier'));
$category_filter = max(0, (int) shop_param('category'));
$stock_filter = shop_param('stock');
$stock_options = $is_shopper ? ['all', 'in_stock'] : ['all', 'in_stock', 'low_stock', 'out_of_stock'];
if (!in_array($stock_filter, $stock_options, true)) {
    $stock_filter = 'all';
}
$min_price = shop_price('min_price');
$max_price = shop_price('max_price');
if ($min_price !== null && $max_price !== null && $min_price > $max_price) {
    [$min_price, $max_price] = [$max_price, $min_price];
}

$sold_sql = "(SELECT COALESCE(SUM(oi.quantity), 0) FROM order_items oi JOIN orders o ON o.id = oi.order_id
              WHERE oi.product_id = p.id AND o.status <> 'cancelled')";
$sort_options = [
    'newest'     => ['Newest first', 'p.created_at DESC, p.id DESC'],
    'popular'    => ['Best selling', "$sold_sql DESC, p.created_at DESC, p.id DESC"],
    'rating'     => ['Top rated', 'avg_rating IS NULL, avg_rating DESC, review_count DESC, p.id DESC'],
    'price_asc'  => ['Price: low to high', 'p.price ASC, p.id DESC'],
    'price_desc' => ['Price: high to low', 'p.price DESC, p.id DESC'],
    'name_asc'   => ['Name: A to Z', 'p.name ASC, p.id DESC'],
];
$sort = shop_param('sort');
if (!isset($sort_options[$sort])) {
    $sort = 'newest';
}

// ---- Which products this role may see at all ----
$base_where = [];
$base_params = [];
if ($role === 'supplier') {
    $base_where[] = 'p.supplier_id = ? AND COALESCE(p.is_deleted, 0) = 0';
    $base_params[] = $viewer_id;
} elseif ($role === 'admin') {
    $base_where[] = 'COALESCE(p.is_deleted, 0) = 0';
} else {
    $base_where[] = STORE_VISIBLE_SQL;
}

$from_sql = 'FROM products p
             JOIN users u ON u.id = p.supplier_id
             LEFT JOIN supplier_profile sp ON sp.user_id = u.id
             LEFT JOIN categories c ON c.id = p.category_id';

// ---- Filters chosen by the user ----
$where = $base_where;
$params = $base_params;

if ($supplier_filter > 0) {
    $where[] = 'p.supplier_id = ?';
    $params[] = $supplier_filter;
}
if ($category_filter > 0) {
    $where[] = 'p.category_id = ?';
    $params[] = $category_filter;
}
if ($min_price !== null) {
    $where[] = 'p.price >= ?';
    $params[] = $min_price;
}
if ($max_price !== null) {
    $where[] = 'p.price <= ?';
    $params[] = $max_price;
}
if ($stock_filter === 'in_stock') {
    $where[] = 'p.stock_quantity > 0';
} elseif ($stock_filter === 'low_stock') {
    $where[] = 'p.stock_quantity > 0 AND p.stock_quantity < 10';
} elseif ($stock_filter === 'out_of_stock') {
    $where[] = 'p.stock_quantity <= 0';
}
// the search condition goes last, so it can be swapped for "close matches" below
$filter_where = $where;
$filter_params = $params;
if ($search !== '') {
    $like = '%' . addcslashes($search, '%_\\') . '%';
    $where[] = '(p.name LIKE ? OR p.description LIKE ? OR c.name LIKE ? OR COALESCE(sp.company_name, u.username) LIKE ?)';
    array_push($params, $like, $like, $like, $like);
}
$where_sql = 'WHERE ' . implode(' AND ', $where);

// ---- Count + one page of results ----
$stmt = $pdo->prepare("SELECT COUNT(*) $from_sql $where_sql");
$stmt->execute($params);
$total = (int) $stmt->fetchColumn();

// ---- Typo-tolerant search for shoppers (includes/smart.php, plain PHP) ----
// No exact match for "hedphones"? Rank the catalog by similarity (words + 3-letter pieces) and
// show the close matches, with a "Did you mean headphones?" suggestion.
$search_fuzzy = false;
$search_suggest = null;
$order_sql = $sort_options[$sort][1];
if ($search !== '' && $total === 0 && $is_shopper) {
    require_once 'includes/python-client.php';
    $catalog = smart_catalog($pdo);
    $search_suggest = smart_did_you_mean($catalog, $search);
    $ranked = smart_keep_close(smart_search_rank($catalog, $search_suggest ?? $search, 48, 0.12));
    if ($ranked) {
        $ids = array_map('intval', array_column($ranked, 'id'));
        $id_list = implode(',', $ids); // integers only
        $where = $filter_where;
        $where[] = "p.id IN ($id_list)";
        $params = $filter_params;
        $where_sql = 'WHERE ' . implode(' AND ', $where);
        $stmt = $pdo->prepare("SELECT COUNT(*) $from_sql $where_sql");
        $stmt->execute($params);
        $total = (int) $stmt->fetchColumn();
        $search_fuzzy = $total > 0;
        if (shop_param('sort') === '') {
            $order_sql = "FIELD(p.id, $id_list)"; // best match first unless a sort was chosen
        }
    }
}

$pages = max(1, (int) ceil($total / STORE_PAGE_SIZE));
$page = min($pages, max(1, (int) shop_param('page')));
$offset = ($page - 1) * STORE_PAGE_SIZE;

$stmt = $pdo->prepare(store_product_sql() . " $where_sql ORDER BY $order_sql LIMIT " . STORE_PAGE_SIZE . " OFFSET $offset");
$stmt->execute($params);
$products = $stmt->fetchAll(PDO::FETCH_ASSOC);

// ---- Sidebar lists (counted inside what this role can see) ----
$base_where_sql = 'WHERE ' . implode(' AND ', $base_where);

$category_counts = [];
$stmt = $pdo->prepare("SELECT p.category_id, COUNT(*) FROM products p JOIN users u ON u.id = p.supplier_id $base_where_sql GROUP BY p.category_id");
$stmt->execute($base_params);
foreach ($stmt->fetchAll(PDO::FETCH_NUM) as $row) {
    $category_counts[(int) $row[0]] = (int) $row[1];
}
$categories = store_categories($pdo);
$footer_categories = $categories;

$stores = [];
if ($role !== 'supplier') {
    $stmt = $pdo->prepare("SELECT u.id, COALESCE(sp.company_name, u.username) AS store_name, COUNT(*) AS cnt
                           FROM products p JOIN users u ON u.id = p.supplier_id
                           LEFT JOIN supplier_profile sp ON sp.user_id = u.id
                           $base_where_sql
                           GROUP BY u.id, store_name
                           ORDER BY store_name");
    $stmt->execute($base_params);
    $stores = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

$category_name = '';
foreach ($categories as $c) {
    if ((int) $c['id'] === $category_filter) {
        $category_name = $c['name'];
    }
}
$store_name = '';
foreach ($stores as $s) {
    if ((int) $s['id'] === $supplier_filter) {
        $store_name = $s['store_name'];
    }
}

// ---- Headings ----
if ($role === 'supplier') {
    $heading = 'My products';
} elseif ($category_name !== '') {
    $heading = $category_name;
} elseif ($store_name !== '') {
    $heading = $store_name;
} elseif ($role === 'admin') {
    $heading = 'All marketplace products';
} else {
    $heading = 'All products';
}
$from_n = $total ? $offset + 1 : 0;
$to_n = $offset + count($products);
$summary = $total === 0 ? 'No products found'
    : ($pages > 1 ? "Showing {$from_n}–{$to_n} of {$total} products" : ($total === 1 ? '1 product' : "$total products"));
if ($search !== '') {
    $summary .= $search_fuzzy ? ' close to "' . ($search_suggest ?? $search) . '"' : ' for "' . $search . '"';
}

// ---- Active filter chips (each link removes one filter) ----
$current = store_current_url();
$remove = function (array $keys) use ($current) {
    $parts = explode('?', $current, 2);
    $q = [];
    if (isset($parts[1])) {
        parse_str($parts[1], $q);
    }
    foreach (array_merge($keys, ['page']) as $k) {
        unset($q[$k]);
    }
    return 'product-list.php' . ($q ? '?' . http_build_query($q) : '');
};
$chips = [];
if ($search !== '') {
    $chips[] = ['"' . $search . '"', $remove(['search'])];
}
if ($category_name !== '') {
    $chips[] = [$category_name, $remove(['category'])];
}
if ($store_name !== '') {
    $chips[] = [$store_name, $remove(['supplier'])];
}
if ($min_price !== null || $max_price !== null) {
    $label = $min_price !== null && $max_price !== null ? store_money($min_price) . ' – ' . store_money($max_price)
        : ($min_price !== null ? 'From ' . store_money($min_price) : 'Up to ' . store_money($max_price));
    $chips[] = [$label, $remove(['min_price', 'max_price'])];
}
if ($stock_filter !== 'all') {
    $stock_labels = ['in_stock' => 'In stock', 'low_stock' => 'Low stock', 'out_of_stock' => 'Out of stock'];
    $chips[] = [$stock_labels[$stock_filter], $remove(['stock'])];
}
$has_filters = !empty($chips);

$card_role = $role === 'guest' ? 'guest' : $role;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo store_e($heading); ?> - ProStock</title>
    <meta name="description" content="Shop products from independent sellers on ProStock. Filter by category, store and price.">
    <?php store_head_assets(); ?>
</head>
<body class="st-page">
    <a class="st-skip" href="#results">Skip to results</a>
    <?php include 'includes/navbar.php'; ?>

    <main class="st-main">
        <div class="st-container">
            <?php store_flash(); ?>

            <?php if ($is_shopper): ?>
                <nav aria-label="Breadcrumb">
                    <ol class="st-crumbs">
                        <li><a href="index.php">Home</a></li>
                        <li><a href="product-list.php">Shop</a></li>
                        <?php if ($category_name !== '' || $store_name !== ''): ?>
                            <li aria-current="page"><?php echo store_e($heading); ?></li>
                        <?php endif; ?>
                    </ol>
                </nav>
            <?php endif; ?>

            <div class="st-toolbar">
                <div>
                    <h1><?php echo store_e($heading); ?></h1>
                    <p><?php echo store_e($summary); ?></p>
                </div>
                <div class="st-toolbar-right">
                    <button type="button" class="st-btn st-btn-outline st-filter-toggle" data-filter-toggle aria-controls="shopFilters" aria-expanded="false">
                        <i class="fas fa-sliders"></i> Filters<?php echo $has_filters ? ' (' . count($chips) . ')' : ''; ?>
                    </button>
                    <form method="GET" action="product-list.php" class="st-sort" data-clean>
                        <?php foreach (['search', 'supplier', 'category', 'min_price', 'max_price', 'stock'] as $k): ?>
                            <?php if (shop_param($k) !== ''): ?>
                                <input type="hidden" name="<?php echo $k; ?>" value="<?php echo store_e(shop_param($k)); ?>">
                            <?php endif; ?>
                        <?php endforeach; ?>
                        <label for="sortSelect">Sort</label>
                        <select id="sortSelect" name="sort" class="st-select" data-autosubmit>
                            <?php foreach ($sort_options as $key => $opt): ?>
                                <option value="<?php echo $key; ?>" <?php echo $sort === $key ? 'selected' : ''; ?>><?php echo $opt[0]; ?></option>
                            <?php endforeach; ?>
                        </select>
                        <noscript><button type="submit" class="st-btn st-btn-sm st-btn-outline">Go</button></noscript>
                    </form>
                    <?php if ($role === 'supplier'): ?>
                        <div class="st-owner-bar">
                            <a href="supplier-export-products-csv.php" class="st-btn st-btn-outline"><i class="fas fa-file-csv"></i> CSV</a>
                            <a href="supplier-export-products-pdf.php" target="_blank" rel="noopener" class="st-btn st-btn-outline"><i class="fas fa-file-pdf"></i> PDF</a>
                            <a href="add-product.php" class="st-btn st-btn-success"><i class="fas fa-plus"></i> Add product</a>
                        </div>
                    <?php elseif ($role === 'admin'): ?>
                        <div class="st-owner-bar">
                            <a href="manage-products.php" class="st-btn st-btn-outline"><i class="fas fa-sliders"></i> Product manager</a>
                            <a href="add-product.php" class="st-btn st-btn-success"><i class="fas fa-plus"></i> Add product</a>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($has_filters): ?>
                <div class="st-chips" aria-label="Active filters">
                    <?php foreach ($chips as $chip): ?>
                        <a class="st-chip" href="<?php echo store_e($chip[1]); ?>" aria-label="Remove filter <?php echo store_e($chip[0]); ?>">
                            <?php echo store_e($chip[0]); ?> <i class="fas fa-xmark"></i>
                        </a>
                    <?php endforeach; ?>
                    <a class="st-chip" href="product-list.php<?php echo $sort !== 'newest' ? '?sort=' . $sort : ''; ?>">Clear all</a>
                </div>
            <?php endif; ?>

            <?php if ($search_fuzzy || ($search_suggest !== null && $total === 0)): ?>
                <div class="st-didyoumean" role="status">
                    <i class="fas fa-wand-magic-sparkles" aria-hidden="true"></i>
                    <span>
                        No exact matches for <strong>"<?php echo store_e($search); ?>"</strong>.
                        <?php if ($search_suggest !== null): ?>
                            <?php $dym_query = array_diff_key($_GET, ['page' => 1]); $dym_query['search'] = $search_suggest; ?>
                            Did you mean <a href="product-list.php?<?php echo store_e(http_build_query($dym_query)); ?>"><strong><?php echo store_e($search_suggest); ?></strong></a>?
                        <?php endif; ?>
                        <?php if ($search_fuzzy): ?>Showing the closest products instead.<?php endif; ?>
                    </span>
                </div>
            <?php endif; ?>

            <div class="st-shop">
                <?php /* On phones and tablets js/store.js turns this panel into a drawer that slides in from the left */ ?>
                <form method="GET" action="product-list.php" class="st-filters" id="shopFilters" aria-label="Filter products" data-clean>
                    <h2 class="st-filters-title">Filters
                        <span class="st-filters-title-end">
                            <?php if ($has_filters): ?><a href="product-list.php">Clear</a><?php endif; ?>
                            <button type="button" class="st-filters-close" data-filter-close aria-label="Close filters"><i class="fas fa-xmark" aria-hidden="true"></i></button>
                        </span>
                    </h2>
                    <input type="hidden" name="sort" value="<?php echo store_e($sort); ?>">

                    <div class="st-filter-group">
                        <h3><label for="filterSearch">Search</label></h3>
                        <input type="search" id="filterSearch" name="search" class="st-input" value="<?php echo store_e($search); ?>"
                               placeholder="Product, category or store" maxlength="100">
                    </div>

                    <fieldset class="st-filter-group">
                        <legend>Category</legend>
                        <ul class="st-filter-list">
                            <li><label><input type="radio" name="category" value="" data-autosubmit-radio <?php echo $category_filter === 0 ? 'checked' : ''; ?>> All categories</label></li>
                            <?php foreach ($categories as $c):
                                $n = $category_counts[(int) $c['id']] ?? 0;
                                if ($n === 0 && (int) $c['id'] !== $category_filter) {
                                    continue;
                                } ?>
                                <li><label>
                                    <input type="radio" name="category" value="<?php echo (int) $c['id']; ?>" data-autosubmit-radio <?php echo $category_filter === (int) $c['id'] ? 'checked' : ''; ?>>
                                    <?php echo store_e($c['name']); ?> <span class="count"><?php echo $n; ?></span>
                                </label></li>
                            <?php endforeach; ?>
                        </ul>
                    </fieldset>

                    <?php if ($role !== 'supplier' && count($stores) > 1): ?>
                        <fieldset class="st-filter-group">
                            <legend>Store</legend>
                            <ul class="st-filter-list">
                                <li><label><input type="radio" name="supplier" value="" data-autosubmit-radio <?php echo $supplier_filter === 0 ? 'checked' : ''; ?>> All stores</label></li>
                                <?php foreach ($stores as $s): ?>
                                    <li><label>
                                        <input type="radio" name="supplier" value="<?php echo (int) $s['id']; ?>" data-autosubmit-radio <?php echo $supplier_filter === (int) $s['id'] ? 'checked' : ''; ?>>
                                        <?php echo store_e($s['store_name']); ?> <span class="count"><?php echo (int) $s['cnt']; ?></span>
                                    </label></li>
                                <?php endforeach; ?>
                            </ul>
                        </fieldset>
                    <?php endif; ?>

                    <fieldset class="st-filter-group">
                        <legend>Price (₹)</legend>
                        <div class="st-price-row">
                            <input type="number" name="min_price" class="st-input" min="0" step="1" inputmode="numeric" placeholder="Min" aria-label="Minimum price"
                                   value="<?php echo $min_price !== null ? store_e($min_price + 0) : ''; ?>">
                            <span aria-hidden="true">–</span>
                            <input type="number" name="max_price" class="st-input" min="0" step="1" inputmode="numeric" placeholder="Max" aria-label="Maximum price"
                                   value="<?php echo $max_price !== null ? store_e($max_price + 0) : ''; ?>">
                        </div>
                    </fieldset>

                    <fieldset class="st-filter-group">
                        <legend>Availability</legend>
                        <?php if ($is_shopper): ?>
                            <label class="st-check"><input type="checkbox" name="stock" value="in_stock" data-autosubmit-radio <?php echo $stock_filter === 'in_stock' ? 'checked' : ''; ?>> Hide sold-out items</label>
                        <?php else: ?>
                            <ul class="st-filter-list">
                                <?php foreach (['all' => 'Everything', 'in_stock' => 'In stock', 'low_stock' => 'Low stock (under 10)', 'out_of_stock' => 'Out of stock'] as $k => $lbl): ?>
                                    <li><label><input type="radio" name="stock" value="<?php echo $k; ?>" data-autosubmit-radio <?php echo $stock_filter === $k ? 'checked' : ''; ?>> <?php echo $lbl; ?></label></li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </fieldset>

                    <div class="st-filter-actions">
                        <button type="submit" class="st-btn st-btn-primary"><i class="fas fa-check"></i> Apply</button>
                        <?php if ($has_filters): ?>
                            <a href="product-list.php" class="st-btn st-btn-outline">Reset</a>
                        <?php endif; ?>
                    </div>
                </form>
                <div class="st-drawer-backdrop" data-filter-backdrop hidden></div>

                <section id="results" aria-label="Products">
                    <?php if (!$products): ?>
                        <div class="st-empty">
                            <i class="fas <?php echo $has_filters ? 'fa-magnifying-glass' : 'fa-box-open'; ?>"></i>
                            <?php if ($role === 'supplier' && !$has_filters): ?>
                                <h2>You haven't added any products yet</h2>
                                <p>Add your first product and it will appear in the shop straight away.</p>
                                <div class="st-empty-actions">
                                    <a href="add-product.php" class="st-btn st-btn-success"><i class="fas fa-plus"></i> Add your first product</a>
                                </div>
                            <?php elseif ($has_filters): ?>
                                <h2>Nothing matches these filters</h2>
                                <p>Try a shorter search, another category, or a wider price range.</p>
                                <div class="st-empty-actions">
                                    <a href="product-list.php" class="st-btn st-btn-primary">Clear all filters</a>
                                </div>
                            <?php else: ?>
                                <h2>No products yet</h2>
                                <p>Sellers haven't listed anything yet. Please check back soon.</p>
                            <?php endif; ?>
                        </div>
                    <?php else: ?>
                        <div class="st-grid">
                            <?php foreach ($products as $p) {
                                store_product_card($p, $card_role, $viewer_id, $current);
                            } ?>
                        </div>

                        <?php if ($pages > 1): ?>
                            <nav class="st-pager" aria-label="Pages">
                                <?php if ($page > 1): ?>
                                    <a href="<?php echo store_e(store_url_with($current, 'page', $page - 1)); ?>" rel="prev"><i class="fas fa-chevron-left"></i><span class="st-sr">&nbsp;Previous</span></a>
                                <?php else: ?>
                                    <span class="disabled" aria-hidden="true"><i class="fas fa-chevron-left"></i></span>
                                <?php endif; ?>

                                <?php
                                $shown = [];
                                for ($i = 1; $i <= $pages; $i++) {
                                    if ($i === 1 || $i === $pages || abs($i - $page) <= 1) {
                                        $shown[] = $i;
                                    }
                                }
                                $prev = 0;
                                foreach ($shown as $i):
                                    if ($i - $prev > 1): ?>
                                        <span class="disabled" aria-hidden="true">…</span>
                                    <?php endif;
                                    $prev = $i;
                                    if ($i === $page): ?>
                                        <span class="current" aria-current="page"><?php echo $i; ?></span>
                                    <?php else: ?>
                                        <a href="<?php echo store_e(store_url_with($current, 'page', $i)); ?>" aria-label="Page <?php echo $i; ?>"><?php echo $i; ?></a>
                                    <?php endif;
                                endforeach; ?>

                                <?php if ($page < $pages): ?>
                                    <a href="<?php echo store_e(store_url_with($current, 'page', $page + 1)); ?>" rel="next"><span class="st-sr">Next&nbsp;</span><i class="fas fa-chevron-right"></i></a>
                                <?php else: ?>
                                    <span class="disabled" aria-hidden="true"><i class="fas fa-chevron-right"></i></span>
                                <?php endif; ?>
                            </nav>
                        <?php endif; ?>
                    <?php endif; ?>
                </section>
            </div>
        </div>
    </main>

    <?php include 'includes/footer.php'; ?>
</body>
</html>
