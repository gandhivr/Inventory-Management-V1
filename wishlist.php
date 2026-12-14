<?php
/**
 * Wishlist (buyers): products saved for later with the heart button.
 * - Products that are for sale show as normal product cards (heart = remove, "Add" = to cart).
 * - Saved products that were removed, or whose seller is no longer active, are listed
 *   separately so the buyer can clear them.
 */
session_start();
require_once 'config/database.php';
require_once 'includes/store.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'buyer') {
    header('Location: login.php?' . http_build_query(['redirect' => 'wishlist.php', 'notice' => 'Sign in to see your wishlist.']));
    exit();
}

$user_id = (int) $_SESSION['user_id'];
$role = 'buyer';
store_wishlist_ids($pdo, $user_id);

$saved = [];
$gone = [];
$load_error = false;
try {
    $stmt = $pdo->prepare(store_product_sql() . "
        JOIN wishlist w ON w.product_id = p.id AND w.user_id = ?
        WHERE " . STORE_VISIBLE_SQL . "
        ORDER BY w.created_at DESC, w.id DESC");
    $stmt->execute([$user_id]);
    $saved = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare("SELECT p.id, p.name, p.image
                           FROM wishlist w
                           JOIN products p ON p.id = w.product_id
                           JOIN users u ON u.id = p.supplier_id
                           WHERE w.user_id = ? AND NOT (" . STORE_VISIBLE_SQL . ")
                           ORDER BY w.created_at DESC");
    $stmt->execute([$user_id]);
    $gone = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('wishlist: ' . $e->getMessage());
    $load_error = true;
}

$in_stock = 0;
foreach ($saved as $p) {
    if ((int) $p['stock_quantity'] > 0) {
        $in_stock++;
    }
}
$footer_categories = store_categories($pdo);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Your wishlist - ProStock</title>
    <?php store_head_assets(); ?>
    <style>
        .wl-cell { display: flex; min-width: 0; }
        .wl-cell > .pcard { flex: 1; min-width: 0; }
        .wl-gone { list-style: none; margin: 0; padding: 0; display: grid; gap: .5rem; }
        .wl-gone li { display: grid; grid-template-columns: 64px minmax(0, 1fr) auto; gap: .8rem; align-items: center; background: #fff; border: 1px solid var(--st-border); border-radius: 12px; padding: .6rem .8rem; }
        .wl-gone .od-thumb { opacity: .55; }
        .wl-gone strong { display: block; font-size: .92rem; }
        .wl-gone small { color: var(--st-muted); }
    </style>
</head>
<body class="st-page">
    <a class="st-skip" href="#main">Skip to content</a>
    <?php include 'includes/navbar.php'; ?>

    <main id="main" class="st-main">
        <div class="st-container">
            <div class="st-page-head">
                <div>
                    <h1><i class="fas fa-heart" style="color:#e11d48"></i> Your wishlist</h1>
                    <?php if ($saved): ?>
                        <p><?php echo count($saved); ?> saved <?php echo count($saved) === 1 ? 'product' : 'products'; ?> &middot; <?php echo $in_stock; ?> in stock</p>
                    <?php endif; ?>
                </div>
                <a href="product-list.php" class="st-btn st-btn-outline"><i class="fas fa-store"></i> Keep browsing</a>
            </div>

            <?php store_flash(); ?>
            <?php if ($load_error): ?>
                <div class="st-alert st-alert-error" role="alert"><i class="fas fa-circle-exclamation"></i><span>We couldn't load your wishlist. Please refresh the page.</span></div>
            <?php endif; ?>

            <?php if (!$saved && !$gone && !$load_error): ?>
                <div class="st-empty">
                    <i class="far fa-heart"></i>
                    <h2>Your wishlist is empty</h2>
                    <p>Tap the <i class="far fa-heart"></i> on any product to save it here for later.</p>
                    <div class="st-empty-actions">
                        <a href="product-list.php" class="st-btn st-btn-primary"><i class="fas fa-store"></i> Browse products</a>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($saved): ?>
                <div class="st-grid">
                    <?php foreach ($saved as $p): ?>
                        <div class="wl-cell" data-wish-item><?php store_product_card($p, $role, $user_id, 'wishlist.php'); ?></div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php if ($gone): ?>
                <section class="st-section" aria-labelledby="goneTitle">
                    <div class="st-section-head">
                        <div>
                            <h2 id="goneTitle">No longer available</h2>
                            <p>These saved products were removed from the shop.</p>
                        </div>
                    </div>
                    <ul class="wl-gone">
                        <?php foreach ($gone as $g): $img = store_image($g['image'], true); ?>
                            <li data-wish-item>
                                <span class="od-thumb"><?php if ($img): ?><img src="<?php echo store_e($img); ?>" alt="" loading="lazy" width="480" height="360"><?php else: ?><i class="fas fa-box-open"></i><?php endif; ?></span>
                                <div><strong><?php echo store_e($g['name']); ?></strong><small>Not for sale any more</small></div>
                                <form action="wishlist-toggle.php" method="POST" data-wish>
                                    <?php echo csrf_field(); ?>
                                    <input type="hidden" name="product_id" value="<?php echo (int) $g['id']; ?>">
                                    <input type="hidden" name="action" value="remove">
                                    <input type="hidden" name="return" value="wishlist.php">
                                    <button type="submit" class="ct-link danger"><i class="fas fa-trash-can"></i> Remove</button>
                                </form>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </section>
            <?php endif; ?>
        </div>
    </main>

    <?php include 'includes/footer.php'; ?>
</body>
</html>
