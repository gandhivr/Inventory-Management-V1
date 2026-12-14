<?php
/**
 * Stock & price editor (seller)
 * - All of the seller's products in one table; change prices and stock for many products and save once
 * - Filters: all / low stock / sold out, search by name, category; sort by name, stock, price or sales
 * - Only rows that really changed are saved; if any row is wrong nothing is saved and the rows are marked
 * - Quick restock from the Seller Hub ("Add 20") posts here with action=restock
 */
require_once 'config/database.php';
require_once 'includes/seller.php';

$user_id = seller_require_login();
$role = 'supplier';

$filters = [
    'all' => 'All products',
    'low' => 'Low stock',
    'out' => 'Sold out',
];
$sorts = [
    'name'  => ['label' => 'Name (A–Z)',        'sql' => 'p.name ASC, p.id ASC'],
    'stock' => ['label' => 'Stock (low first)',  'sql' => 'p.stock_quantity ASC, p.name ASC'],
    'price' => ['label' => 'Price (high first)', 'sql' => 'p.price DESC, p.name ASC'],
    'new'   => ['label' => 'Newest first',       'sql' => 'p.created_at DESC, p.id DESC'],
];

function sp_param($key)
{
    return isset($_GET[$key]) && is_string($_GET[$key]) ? trim($_GET[$key]) : '';
}

/** The editor's URL with the current filters (used to come back after saving). */
function sp_url(array $params)
{
    $defaults = ['filter' => 'all', 'sort' => 'name', 'q' => '', 'cat' => 0];
    $out = [];
    foreach ($params as $key => $value) {
        if ($value === null || (array_key_exists($key, $defaults) && (string) $value === (string) $defaults[$key])) {
            continue; // leave defaults out so the URL stays short
        }
        $out[$key] = $value;
    }
    return 'supplier-products.php' . ($out ? '?' . http_build_query($out) : '');
}

/** Go back to a seller page with a message. */
function sp_redirect($return, $key, $message)
{
    header('Location: ' . store_url_with($return, $key, $message));
    exit();
}

$posted = [];        // product id => ['price' => text, 'stock' => text] typed by the seller (kept after an error)
$row_errors = [];    // product id => error text
$page_error = '';

/* ---------- Saving ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $return = seller_safe_return($_POST['return'] ?? '') ?? 'supplier-products.php';
    if (!csrf_valid()) {
        sp_redirect($return, 'error', 'Your session expired. Please reload the page and try again.');
    }
    $action = isset($_POST['action']) && is_string($_POST['action']) ? $_POST['action'] : 'save';

    if ($action === 'restock') {
        $pid = isset($_POST['product_id']) && is_scalar($_POST['product_id']) ? (int) $_POST['product_id'] : 0;
        [$add, $err] = seller_parse_stock($_POST['add'] ?? '');
        if ($err !== null || $add < 1) {
            sp_redirect($return, 'error', 'Enter how many units to add (1 or more).');
        }
        try {
            $stmt = $pdo->prepare('UPDATE products SET stock_quantity = stock_quantity + ?
                                   WHERE id = ? AND supplier_id = ? AND COALESCE(is_deleted, 0) = 0 AND stock_quantity + ? <= ?');
            $stmt->execute([$add, $pid, $user_id, $add, SELLER_MAX_STOCK]);
            if ($stmt->rowCount() !== 1) {
                sp_redirect($return, 'error', 'That product could not be restocked. It may have been removed, or the stock would go over ' . number_format(SELLER_MAX_STOCK) . '.');
            }
            $stmt = $pdo->prepare('SELECT name, stock_quantity FROM products WHERE id = ?');
            $stmt->execute([$pid]);
            $p = $stmt->fetch(PDO::FETCH_ASSOC);
            sp_redirect($return, 'success', 'Added ' . $add . ' to ' . $p['name'] . '. It now has ' . (int) $p['stock_quantity'] . ' in stock.');
        } catch (PDOException $e) {
            error_log('supplier-products restock: ' . $e->getMessage());
            sp_redirect($return, 'error', 'The stock could not be updated. Please try again.');
        }
    }

    // Save the table
    $rows = isset($_POST['rows']) && is_array($_POST['rows']) ? $_POST['rows'] : [];
    try {
        $stmt = $pdo->prepare('SELECT id, name, price, stock_quantity FROM products WHERE supplier_id = ? AND COALESCE(is_deleted, 0) = 0');
        $stmt->execute([$user_id]);
        $mine = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $mine[(int) $p['id']] = $p;
        }

        $changes = [];
        foreach ($rows as $pid => $row) {
            $pid = (int) $pid;
            if (!is_array($row) || !isset($mine[$pid])) {
                continue; // not this seller's product (or removed meanwhile): ignored
            }
            $price_text = isset($row['price']) && is_scalar($row['price']) ? trim((string) $row['price']) : '';
            $stock_text = isset($row['stock']) && is_scalar($row['stock']) ? trim((string) $row['stock']) : '';
            $posted[$pid] = ['price' => $price_text, 'stock' => $stock_text];

            [$price, $perr] = seller_parse_price($price_text);
            [$stock, $serr] = seller_parse_stock($stock_text);
            if ($perr !== null || $serr !== null) {
                $row_errors[$pid] = trim(($perr ?? '') . ($perr && $serr ? '. ' : '') . ($serr ?? '')) . '.';
                continue;
            }
            $old_price = round((float) $mine[$pid]['price'], 2);
            $old_stock = (int) $mine[$pid]['stock_quantity'];
            if (abs($price - $old_price) >= 0.005 || $stock !== $old_stock) {
                $changes[$pid] = ['price' => $price, 'stock' => $stock];
            }
        }

        if ($row_errors) {
            $n = count($row_errors);
            $page_error = 'Nothing was saved. Please fix the ' . ($n === 1 ? 'highlighted row' : "$n highlighted rows") . ' and save again.';
        } elseif (!$changes) {
            sp_redirect($return, 'success', 'No changes to save.');
        } else {
            $pdo->beginTransaction();
            $upd = $pdo->prepare('UPDATE products SET price = ?, stock_quantity = ? WHERE id = ? AND supplier_id = ? AND COALESCE(is_deleted, 0) = 0');
            foreach ($changes as $pid => $c) {
                $upd->execute([$c['price'], $c['stock'], $pid, $user_id]);
            }
            $pdo->commit();
            $n = count($changes);
            sp_redirect($return, 'success', 'Saved ' . $n . ' ' . ($n === 1 ? 'product' : 'products') . '.');
        }
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('supplier-products save: ' . $e->getMessage());
        $page_error = 'Nothing was saved because of a database error. Please try again.';
    }
}

/* ---------- Listing ---------- */
$filter = isset($filters[sp_param('filter')]) ? sp_param('filter') : 'all';
$sort = isset($sorts[sp_param('sort')]) ? sp_param('sort') : 'name';
$q = mb_substr(sp_param('q'), 0, 80);
$cat = max(0, (int) sp_param('cat'));
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // After an error, show the same view the seller saved from
    $ret = seller_safe_return($_POST['return'] ?? '') ?? '';
    $query = [];
    parse_str((string) parse_url($ret, PHP_URL_QUERY), $query);
    $filter = isset($query['filter'], $filters[$query['filter']]) ? $query['filter'] : $filter;
    $sort = isset($query['sort'], $sorts[$query['sort']]) ? $query['sort'] : $sort;
    $q = isset($query['q']) && is_string($query['q']) ? mb_substr(trim($query['q']), 0, 80) : $q;
    $cat = isset($query['cat']) ? max(0, (int) $query['cat']) : $cat;
}
$self_url = sp_url(['filter' => $filter, 'sort' => $sort, 'q' => $q, 'cat' => $cat]);

$products = [];
$counts = ['all' => 0, 'low' => 0, 'out' => 0];
$sold = [];
try {
    $stmt = $pdo->prepare('SELECT COUNT(*) AS all_n, COALESCE(SUM(stock_quantity < ' . SELLER_LOW_STOCK . '), 0) AS low_n, COALESCE(SUM(stock_quantity <= 0), 0) AS out_n
                           FROM products WHERE supplier_id = ? AND COALESCE(is_deleted, 0) = 0');
    $stmt->execute([$user_id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $counts = ['all' => (int) $row['all_n'], 'low' => (int) $row['low_n'], 'out' => (int) $row['out_n']];

    $where = ['p.supplier_id = ?', 'COALESCE(p.is_deleted, 0) = 0'];
    $args = [$user_id];
    if ($filter === 'low') {
        $where[] = 'p.stock_quantity < ' . SELLER_LOW_STOCK;
    } elseif ($filter === 'out') {
        $where[] = 'p.stock_quantity <= 0';
    }
    if ($q !== '') {
        $where[] = 'p.name LIKE ?';
        $args[] = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
    }
    if ($cat > 0) {
        $where[] = 'p.category_id = ?';
        $args[] = $cat;
    }
    $stmt = $pdo->prepare('SELECT p.id, p.name, p.image, p.price, p.stock_quantity, p.is_hidden, p.hidden_reason, c.name AS category_name
                           FROM products p LEFT JOIN categories c ON c.id = p.category_id
                           WHERE ' . implode(' AND ', $where) . ' ORDER BY ' . $sorts[$sort]['sql'] . ' LIMIT 500');
    $stmt->execute($args);
    $products = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $sold = seller_units_sold($pdo, $user_id, 30);
} catch (PDOException $e) {
    error_log('supplier-products list: ' . $e->getMessage());
    $page_error = $page_error ?: 'Your products could not be loaded. Please refresh the page.';
}

// After an error, rows the seller changed but that are not in this view would be lost: show them too
if ($posted) {
    $shown = array_flip(array_map('intval', array_column($products, 'id')));
    $missing = array_diff_key($posted, $shown);
    if ($missing) {
        $ids = implode(',', array_map('intval', array_keys($missing)));
        $extra = $pdo->query("SELECT p.id, p.name, p.image, p.price, p.stock_quantity, p.is_hidden, p.hidden_reason, c.name AS category_name
                              FROM products p LEFT JOIN categories c ON c.id = p.category_id
                              WHERE p.id IN ($ids) AND p.supplier_id = " . (int) $user_id . ' AND COALESCE(p.is_deleted, 0) = 0')->fetchAll(PDO::FETCH_ASSOC);
        $products = array_merge($extra, $products);
    }
}

/** Price as typed in the input: 1299 or 249.50 */
function sp_price_value($price)
{
    $price = round((float) $price, 2);
    return floor($price) == $price ? (string) (int) $price : number_format($price, 2, '.', '');
}

$categories = store_categories($pdo);
$footer_categories = $categories;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Stock &amp; prices - Seller Hub - ProStock</title>
    <?php store_head_assets(); ?>
    <?php seller_head_assets(); ?>
</head>
<body class="st-page">
    <a class="st-skip" href="#main">Skip to content</a>
    <?php include 'includes/navbar.php'; ?>

    <main id="main" class="st-main">
        <div class="st-container">
            <div class="st-page-head">
                <div>
                    <h1>Stock &amp; prices</h1>
                    <p>Change prices and stock for many products, then save once. Only the rows you change are saved.</p>
                </div>
                <div class="sh-actions">
                    <a href="add-product.php" class="st-btn st-btn-primary"><i class="fas fa-plus"></i> Add product</a>
                    <a href="supplier-import.php" class="st-btn st-btn-outline"><i class="fas fa-file-import"></i> Import CSV</a>
                    <a href="product-list.php" class="st-btn st-btn-outline"><i class="fas fa-grip"></i> Card view</a>
                </div>
            </div>

            <?php store_flash(); ?>
            <?php if ($page_error !== ''): ?>
                <div class="st-alert st-alert-error" role="alert"><i class="fas fa-circle-exclamation"></i><span><?php echo store_e($page_error); ?></span></div>
            <?php endif; ?>

            <div class="sp-toolbar">
                <nav class="od-tabs" aria-label="Filter products">
                    <?php foreach ($filters as $key => $label): ?>
                        <a href="<?php echo store_e(sp_url(['filter' => $key, 'sort' => $sort, 'q' => $q, 'cat' => $cat])); ?>" class="<?php echo $filter === $key ? 'active' : ''; ?>"<?php echo $filter === $key ? ' aria-current="page"' : ''; ?>>
                            <?php echo $label; ?> <span class="n"><?php echo $counts[$key]; ?></span>
                        </a>
                    <?php endforeach; ?>
                </nav>
                <form method="GET" action="supplier-products.php" role="search">
                    <?php if ($filter !== 'all'): ?><input type="hidden" name="filter" value="<?php echo store_e($filter); ?>"><?php endif; ?>
                    <label class="st-sr" for="spQ">Search your products</label>
                    <input type="search" id="spQ" name="q" class="st-input" placeholder="Search by name" value="<?php echo store_e($q); ?>">
                    <label class="st-sr" for="spCat">Category</label>
                    <select id="spCat" name="cat" class="st-select">
                        <option value="0">All categories</option>
                        <?php foreach ($categories as $c): ?>
                            <option value="<?php echo (int) $c['id']; ?>"<?php echo $cat === (int) $c['id'] ? ' selected' : ''; ?>><?php echo store_e($c['name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <label class="st-sr" for="spSort">Sort</label>
                    <select id="spSort" name="sort" class="st-select">
                        <?php foreach ($sorts as $key => $s): ?>
                            <option value="<?php echo $key; ?>"<?php echo $sort === $key ? ' selected' : ''; ?>><?php echo $s['label']; ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" class="st-btn st-btn-outline"><i class="fas fa-magnifying-glass"></i> Apply</button>
                </form>
            </div>

            <?php if (!$products): ?>
                <div class="st-empty">
                    <i class="fas fa-boxes-stacked"></i>
                    <?php if ($counts['all'] === 0): ?>
                        <h2>No products yet</h2>
                        <p>Add your first product, or import many at once from a CSV file.</p>
                        <div class="st-empty-actions">
                            <a href="add-product.php" class="st-btn st-btn-primary"><i class="fas fa-plus"></i> Add product</a>
                            <a href="supplier-import.php" class="st-btn st-btn-outline"><i class="fas fa-file-import"></i> Import CSV</a>
                        </div>
                    <?php else: ?>
                        <h2>No products match</h2>
                        <p>Try another filter or search.</p>
                        <div class="st-empty-actions"><a href="supplier-products.php" class="st-btn st-btn-outline">Show all products</a></div>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <form method="POST" action="supplier-products.php" data-stock-editor novalidate>
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="action" value="save">
                    <input type="hidden" name="return" value="<?php echo store_e($self_url); ?>">
                    <div class="st-card" style="padding:.5rem .75rem">
                        <table class="st-table sp-table">
                            <thead>
                                <tr>
                                    <th scope="col">Product</th>
                                    <th scope="col">Price</th>
                                    <th scope="col">Stock</th>
                                    <th scope="col">Status</th>
                                    <th scope="col" class="num">Sold (30 days)</th>
                                    <th scope="col"><span class="st-sr">Actions</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($products as $p):
                                    $pid = (int) $p['id'];
                                    $img = store_image($p['image'], true);
                                    $orig_price = sp_price_value($p['price']);
                                    $orig_stock = (string) (int) $p['stock_quantity'];
                                    $price_val = $posted[$pid]['price'] ?? $orig_price;
                                    $stock_val = $posted[$pid]['stock'] ?? $orig_stock;
                                    $st = store_stock($p['stock_quantity']);
                                    $err = $row_errors[$pid] ?? null; ?>
                                    <tr data-row class="<?php echo $err ? 'has-error' : ''; ?>">
                                        <td class="c-name">
                                            <div class="sp-name">
                                                <span class="sh-thumb"><?php if ($img): ?><img src="<?php echo store_e($img); ?>" alt="" loading="lazy" width="480" height="360"><?php else: ?><i class="fas fa-box-open"></i><?php endif; ?></span>
                                                <div>
                                                    <a href="product.php?id=<?php echo $pid; ?>" id="pn-<?php echo $pid; ?>"><?php echo store_e($p['name']); ?></a>
                                                    <small>#<?php echo $pid; ?><?php echo !empty($p['category_name']) ? ' · ' . store_e($p['category_name']) : ''; ?></small>
                                                    <?php if ($err): ?><span class="sp-err" role="alert"><i class="fas fa-circle-exclamation"></i> <?php echo store_e($err); ?></span><?php endif; ?>
                                                </div>
                                            </div>
                                        </td>
                                        <td data-label="Price">
                                            <span class="sp-field">
                                                <span aria-hidden="true">₹</span>
                                                <input type="text" inputmode="decimal" name="rows[<?php echo $pid; ?>][price]" value="<?php echo store_e($price_val); ?>"
                                                       data-orig="<?php echo store_e($orig_price); ?>" aria-label="Price of <?php echo store_e($p['name']); ?> in rupees" autocomplete="off">
                                            </span>
                                        </td>
                                        <td data-label="Stock">
                                            <span class="sp-field stock">
                                                <input type="text" inputmode="numeric" name="rows[<?php echo $pid; ?>][stock]" value="<?php echo store_e($stock_val); ?>"
                                                       data-orig="<?php echo store_e($orig_stock); ?>" aria-label="Stock of <?php echo store_e($p['name']); ?>" autocomplete="off">
                                            </span>
                                        </td>
                                        <td data-label="Status">
                                            <?php if ((int) ($p['is_hidden'] ?? 0) === 1): ?>
                                                <span class="sh-pill out" title="<?php echo store_e($p['hidden_reason']); ?>"><i class="fas fa-eye-slash"></i> Hidden by admin</span>
                                                <small class="sp-hidden-why"><?php echo store_e($p['hidden_reason']); ?></small>
                                            <?php else: ?>
                                                <span class="sh-pill <?php echo $st['cls']; ?>"><?php echo store_e($st['label']); ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td data-label="Sold (30 days)" class="num"><?php echo (int) ($sold[$pid] ?? 0); ?></td>
                                        <td class="c-actions">
                                            <div class="sp-row-actions">
                                                <a href="update-product.php?id=<?php echo $pid; ?>" class="st-btn st-btn-sm st-btn-outline" aria-describedby="pn-<?php echo $pid; ?>"><i class="fas fa-pen"></i> Edit</a>
                                                <form method="POST" action="delete-product.php" style="display:contents"
                                                      onsubmit="return confirm('Remove this product from your shop? An admin can restore it later.');">
                                                    <?php echo csrf_field(); ?>
                                                    <input type="hidden" name="id" value="<?php echo $pid; ?>">
                                                    <button type="submit" class="st-btn st-btn-sm st-btn-danger" aria-describedby="pn-<?php echo $pid; ?>"><i class="fas fa-trash"></i><span class="st-sr"> Delete</span></button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="sp-savebar">
                        <span class="count none" data-change-count aria-live="polite">No changes yet</span>
                        <div class="btns">
                            <button type="button" class="st-btn st-btn-outline" data-reset>Undo changes</button>
                            <button type="submit" class="st-btn st-btn-primary" data-save><i class="fas fa-floppy-disk"></i> Save changes</button>
                        </div>
                    </div>
                </form>
            <?php endif; ?>
        </div>
    </main>

    <?php include 'includes/footer.php'; ?>
</body>
</html>
