<?php
/**
 * Product details page: big photo (click to zoom), price, stock, seller, quantity + add to cart,
 * and two rows of related products (same store, same category).
 */
session_start();
require_once 'config/database.php';
require_once 'includes/store.php';
require_once 'includes/reviews.php';
require_once 'includes/python-client.php';
require_once 'includes/recent.php';

$is_logged_in = isset($_SESSION['user_id']);
$role = $is_logged_in ? ($_SESSION['role'] ?? 'guest') : 'guest';
$viewer_id = $is_logged_in ? (int) $_SESSION['user_id'] : 0;
if ($role === 'buyer') {
    store_wishlist_ids($pdo, $viewer_id); // filled hearts on saved products
}

$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
$product = null;

if ($id > 0) {
    // Shoppers only see products that are for sale (not hidden by an admin, seller approved and active).
    // The seller and admins can still open a product that isn't for sale, but nobody sees a deleted one here.
    $where = 'p.id = ? AND COALESCE(p.is_deleted, 0) = 0';
    $params = [$id];
    if ($role !== 'admin') {
        $where .= ' AND ((' . STORE_VISIBLE_SQL . ') OR p.supplier_id = ?)';
        $params[] = $viewer_id;
    }
    $stmt = $pdo->prepare(store_product_sql() . " WHERE $where");
    $stmt->execute($params);
    $product = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

// Why shoppers can't see it (only shown to the seller and admins)
$not_for_sale = '';
if ($product) {
    $stmt = $pdo->prepare('SELECT (CASE WHEN ' . STORE_VISIBLE_SQL . ' THEN 1 ELSE 0 END) AS for_sale,
                                  u.status AS seller_status, sp_x.approval_status
                           FROM products p JOIN users u ON u.id = p.supplier_id
                           LEFT JOIN supplier_profile sp_x ON sp_x.user_id = p.supplier_id
                           WHERE p.id = ? ORDER BY sp_x.id DESC LIMIT 1');
    $stmt->execute([$product['id']]);
    $vis = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($vis && (int) $vis['for_sale'] !== 1) {
        if (!empty($product['is_hidden'])) {
            $not_for_sale = 'Hidden from the shop by an admin' . ($product['hidden_reason'] !== '' ? ': ' . $product['hidden_reason'] : '.');
        } elseif ($vis['seller_status'] !== 'active') {
            $not_for_sale = 'Not in the shop: the seller account is inactive.';
        } elseif ($vis['approval_status'] === 'rejected') {
            $not_for_sale = 'Not in the shop: the store was not approved.';
        } else {
            $not_for_sale = 'Not in the shop yet: the store is waiting for admin approval.';
        }
    }
}

$categories = store_categories($pdo);
$footer_categories = $categories;

$more_from_store = [];
$similar = [];
$in_cart = 0;

if ($product) {
    $base = store_product_sql() . ' WHERE ' . STORE_VISIBLE_SQL . ' AND p.id <> ?';

    $stmt = $pdo->prepare($base . ' AND p.supplier_id = ? ORDER BY p.stock_quantity > 0 DESC, p.created_at DESC, p.id DESC LIMIT 4');
    $stmt->execute([$product['id'], $product['supplier_id']]);
    $more_from_store = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (!empty($product['category_id'])) {
        // Same category, other stores first, closest in price first
        $stmt = $pdo->prepare($base . ' AND p.category_id = ? AND p.supplier_id <> ?
                                       ORDER BY p.stock_quantity > 0 DESC, ABS(p.price - ?) ASC, p.id DESC LIMIT 4');
        $stmt->execute([$product['id'], $product['category_id'], $product['supplier_id'], $product['price']]);
        $similar = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    $py_recs = py_product_recommendations($pdo, [(int) $product['id']], 4);

    // Recently viewed (cookie): show the earlier ones, then remember this product
    $recently_viewed = [];
    if ($role === 'buyer' || $role === 'guest') {
        $recently_viewed = recent_products($pdo, [(int) $product['id']], 8);
        if ($not_for_sale === '') {
            recent_track((int) $product['id']);
        }
    }

    if ($role === 'buyer') {
        $stmt = $pdo->prepare('SELECT COALESCE(SUM(quantity), 0) FROM cart WHERE user_id = ? AND product_id = ?');
        $stmt->execute([$viewer_id, $product['id']]);
        $in_cart = (int) $stmt->fetchColumn();
    }

    // Ratings & reviews: summary, the newest 10 (or all), and whether this buyer may write one
    $review_summary = review_summary($pdo, $product['id']);
    $show_all_reviews = isset($_GET['reviews']) && $_GET['reviews'] === 'all';
    $reviews = review_list($pdo, $product['id'], $show_all_reviews ? null : 10);
    $can_review = ($role === 'buyer') && review_can_write($pdo, $viewer_id, $product['id']);
    $own_review = ($role === 'buyer') ? review_own($pdo, $viewer_id, $product['id']) : null;
} else {
    http_response_code(404);
}

$return_url = $product ? 'product.php?id=' . (int) $product['id'] : 'product-list.php';
// After posting a review the page jumps to the reviews, so its message is shown there instead of at the top
$flash_in_reviews = isset($_GET['rv']);
$page_title = $product ? $product['name'] : 'Product not found';
$meta_desc = $product ? mb_substr(trim(preg_replace('/\s+/', ' ', (string) $product['description'])), 0, 155) : '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo store_e($page_title); ?> - ProStock</title>
    <?php if ($meta_desc !== ''): ?>
        <meta name="description" content="<?php echo store_e($meta_desc); ?>">
    <?php endif; ?>
    <?php store_head_assets(); ?>
</head>
<body class="st-page">
    <a class="st-skip" href="#main">Skip to content</a>
    <?php include 'includes/navbar.php'; ?>

    <main id="main" class="st-main">
        <div class="st-container">
            <?php if (!$flash_in_reviews) { store_flash(); } ?>

            <?php if (!$product): ?>
                <div class="st-empty">
                    <i class="fas fa-box-open"></i>
                    <h2>We couldn't find that product</h2>
                    <p>It may have been removed by the seller, or the link is wrong.</p>
                    <div class="st-empty-actions">
                        <a href="product-list.php" class="st-btn st-btn-primary"><i class="fas fa-store"></i> Browse all products</a>
                        <a href="index.php" class="st-btn st-btn-outline">Go to the home page</a>
                    </div>
                </div>
            <?php else:
                $pid = (int) $product['id'];
                $full = store_image($product['image'], false);
                $stock = store_stock($product['stock_quantity']);
                $qty_max = max(1, min(99, (int) $product['stock_quantity'] - $in_cart));
                $is_owner = ($role === 'supplier' && (int) $product['supplier_id'] === $viewer_id);
                $can_buy = ($role === 'buyer' || $role === 'guest');
                $cat_tone = store_category_tone($product['category_id'] ?? 0);
            ?>
                <nav aria-label="Breadcrumb">
                    <ol class="st-crumbs">
                        <li><a href="index.php">Home</a></li>
                        <li><a href="product-list.php">Shop</a></li>
                        <?php if (!empty($product['category_name'])): ?>
                            <li><a href="product-list.php?category=<?php echo (int) $product['category_id']; ?>"><?php echo store_e($product['category_name']); ?></a></li>
                        <?php endif; ?>
                        <li aria-current="page"><?php echo store_e($product['name']); ?></li>
                    </ol>
                </nav>

                <article class="pd">
                    <div class="pd-gallery">
                        <?php if ($full): ?>
                            <?php /* Mouse: the photo zooms in under the pointer (js/store.js). Click / tap: full-size viewer. */ ?>
                            <button type="button" class="pd-image" data-zoom="<?php echo store_e($full); ?>" data-zoom-alt="<?php echo store_e($product['name']); ?>" data-zoom-lens aria-label="View larger photo of <?php echo store_e($product['name']); ?>">
                                <img src="<?php echo store_e($full); ?>" alt="<?php echo store_e($product['name']); ?>" width="1000" height="750" fetchpriority="high">
                            </button>
                            <span class="pd-zoom-hint"><i class="fas fa-magnifying-glass-plus" aria-hidden="true"></i> <span data-zoom-hint>Click to zoom</span></span>
                        <?php else: ?>
                            <div class="pd-noimg"><i class="fas fa-box-open"></i></div>
                        <?php endif; ?>
                    </div>

                    <div class="pd-info">
                        <?php if (!empty($product['category_name'])): ?>
                            <a class="pd-cat <?php echo $cat_tone; ?>" href="product-list.php?category=<?php echo (int) $product['category_id']; ?>">
                                <i class="fas <?php echo store_category_icon($product['category_name']); ?>"></i> <?php echo store_e($product['category_name']); ?>
                            </a>
                        <?php endif; ?>

                        <h1 class="pd-title"><?php echo store_e($product['name']); ?></h1>
                        <p class="pd-store-line">
                            Sold by <a href="product-list.php?supplier=<?php echo (int) $product['supplier_id']; ?>"><?php echo store_e($product['store_name']); ?></a>
                        </p>
                        <?php if ($review_summary['count'] > 0): ?>
                            <a class="pd-rating-line" href="#reviews">
                                <?php echo store_stars($review_summary['avg']); ?>
                                <span><?php echo number_format($review_summary['avg'], 1); ?> &middot; <?php echo $review_summary['count']; ?> <?php echo $review_summary['count'] === 1 ? 'review' : 'reviews'; ?></span>
                            </a>
                        <?php endif; ?>

                        <div>
                            <div class="pd-price"><?php echo store_money($product['price']); ?></div>
                            <div class="pd-tax">Price per item, shown in Indian Rupees</div>
                        </div>

                        <span class="pd-stock <?php echo $stock['cls']; ?>">
                            <i class="fas <?php echo $stock['cls'] === 'out' ? 'fa-circle-xmark' : ($stock['cls'] === 'low' ? 'fa-triangle-exclamation' : 'fa-circle-check'); ?>"></i>
                            <?php echo store_e($stock['label']); ?>
                        </span>

                        <?php if ($not_for_sale !== '' && ($is_owner || $role === 'admin')): ?>
                            <div class="st-alert st-alert-error" role="status">
                                <i class="fas fa-eye-slash" aria-hidden="true"></i>
                                <span><?php echo store_e($not_for_sale); ?></span>
                            </div>
                        <?php endif; ?>

                        <?php if ($can_buy): ?>
                            <?php if ($stock['cls'] === 'out'): ?>
                                <p class="pd-note">This item is sold out right now. Check back soon, the seller updates stock regularly.</p>
                            <?php elseif ($role === 'buyer' && $in_cart >= (int) $product['stock_quantity']): ?>
                                <div class="st-alert st-alert-info">
                                    <i class="fas fa-cart-shopping"></i>
                                    <span>All <?php echo (int) $product['stock_quantity']; ?> available are already in your cart.</span>
                                    <a href="cart.php" class="st-alert-link">View cart <i class="fas fa-arrow-right"></i></a>
                                </div>
                            <?php else: ?>
                                <?php /* data-add-to-cart: js/store.js adds the chosen quantity without reloading; "Buy now" still posts normally */ ?>
                                <form action="add-to-cart.php" method="POST" class="pd-buy" data-add-to-cart>
                                    <?php echo csrf_field(); ?>
                                    <input type="hidden" name="product_id" value="<?php echo $pid; ?>">
                                    <input type="hidden" name="return" value="<?php echo store_e($return_url); ?>">
                                    <div class="qty" data-qty>
                                        <button type="button" data-step="-1" aria-label="One less">&minus;</button>
                                        <input type="number" name="quantity" value="1" min="1" max="<?php echo $qty_max; ?>" inputmode="numeric" aria-label="Quantity">
                                        <button type="button" data-step="1" aria-label="One more">+</button>
                                    </div>
                                    <button type="submit" class="st-btn st-btn-primary st-btn-lg" data-add-main><i class="fas fa-cart-plus" aria-hidden="true"></i> <span>Add to cart</span></button>
                                    <button type="submit" name="buy_now" value="1" class="st-btn st-btn-outline st-btn-lg"><i class="fas fa-bolt" aria-hidden="true"></i> Buy now</button>
                                </form>
                                <?php if ($role === 'guest'): ?>
                                    <p class="pd-note"><i class="fas fa-circle-info"></i> You'll be asked to sign in first. The item will be waiting in your cart.</p>
                                <?php else: ?>
                                    <p class="pd-note" data-in-cart-note<?php echo $in_cart > 0 ? '' : ' hidden'; ?>><i class="fas fa-cart-shopping" aria-hidden="true"></i> <span>You already have <?php echo $in_cart; ?> in your cart.</span></p>
                                <?php endif; ?>
                            <?php endif; ?>
                            <div class="pd-actions-row">
                                <?php store_wish_button($pid, $return_url, 'pd-wish', true); ?>
                                <?php if ($stock['cls'] === 'out'): ?><span class="pd-note">Save it and find it again in your wishlist.</span><?php endif; ?>
                            </div>
                        <?php elseif ($is_owner): ?>
                            <div class="pd-owner">
                                <strong>This is your product.</strong> <?php echo $not_for_sale === '' ? 'Shoppers see this page exactly like this.' : 'Shoppers can\'t see it right now.'; ?>
                                <?php echo (int) $product['stock_quantity']; ?> in stock.
                                <div><a href="update-product.php?id=<?php echo $pid; ?>" class="st-btn st-btn-primary st-btn-sm"><i class="fas fa-pen"></i> Edit product</a></div>
                            </div>
                        <?php elseif ($role === 'admin'): ?>
                            <div class="pd-owner">
                                <strong>Admin view.</strong> <?php echo (int) $product['stock_quantity']; ?> in stock.
                                <div>
                                    <a href="update-product.php?id=<?php echo $pid; ?>" class="st-btn st-btn-primary st-btn-sm"><i class="fas fa-pen"></i> Edit</a>
                                    <a href="manage-products.php" class="st-btn st-btn-outline st-btn-sm"><i class="fas fa-sliders"></i> Manage products</a>
                                </div>
                            </div>
                        <?php else: ?>
                            <p class="pd-note">Seller accounts can't buy products. Sign in with a buyer account to order this.</p>
                        <?php endif; ?>

                        <ul class="pd-points">
                            <li><i class="fas fa-store"></i><span>Sold and shipped by <?php echo store_e($product['store_name']); ?></span></li>
                            <li><i class="fas fa-boxes-stacked"></i><span>Stock is checked again when you place your order</span></li>
                            <li><i class="fas fa-receipt"></i><span>Follow your order's status from My Orders</span></li>
                        </ul>
                        <div data-qr-box style="display:flex;align-items:center;gap:.85rem;margin-top:1rem;padding:.7rem .9rem;border:1px solid #e2e8f0;border-radius:12px;background:#f8fafc;">
                            <img src="qr-image.php?type=product&amp;id=<?php echo $pid; ?>" alt="QR code for <?php echo store_e($product['name']); ?>" width="68" height="68" loading="lazy" style="border-radius:8px;border:1px solid #e2e8f0;background:#fff;flex-shrink:0;" onerror="var b=this.closest('[data-qr-box]');if(b){b.style.display='none';}">
                            <div style="font-size:.84rem;line-height:1.4;color:#475569;">
                                <strong style="display:block;color:#0f172a;font-size:.88rem;"><i class="fas fa-qrcode" style="color:#0284c7;margin-right:.3rem;"></i> Quick mobile QR</strong>
                                Scan with your phone camera to open or share this product link anytime.
                            </div>
                        </div>
                    </div>
                </article>

                <?php if (trim((string) $product['description']) !== ''): ?>
                    <section class="pd-desc" aria-labelledby="descTitle">
                        <h2 id="descTitle">About this product</h2>
                        <p><?php echo store_e(trim($product['description'])); ?></p>
                        <div class="pd-seller">
                            <span class="st-store-logo <?php echo store_category_tone($product['supplier_id']); ?>"><?php echo store_e(mb_strtoupper(mb_substr($product['store_name'], 0, 1))); ?></span>
                            <div>
                                <strong><?php echo store_e($product['store_name']); ?></strong>
                                <small>Independent seller on ProStock</small>
                            </div>
                            <a href="product-list.php?supplier=<?php echo (int) $product['supplier_id']; ?>" class="st-btn st-btn-outline st-btn-sm">Visit store</a>
                        </div>
                    </section>
                <?php endif; ?>

                <?php if (!empty($py_recs['items'])):
                    // honest heading: "bought together" only when past orders really contain these pairs
                    $rec_bought = max(array_map(fn($r) => (int) ($r['_co_count'] ?? 0), $py_recs['items'])) > 0; ?>
                    <section class="st-section" aria-labelledby="boughtTogetherTitle">
                        <div class="st-section-head">
                            <div>
                                <h2 id="boughtTogetherTitle"><?php echo $rec_bought ? 'Frequently bought together' : 'Recommended for you'; ?></h2>
                                <p><?php echo $rec_bought ? 'Shoppers who ordered this also ordered these' : 'Top-rated picks from the same category'; ?></p>
                            </div>
                            <a class="st-more" href="product-list.php">Browse catalog <i class="fas fa-arrow-right"></i></a>
                        </div>
                        <div class="st-grid">
                            <?php foreach ($py_recs['items'] as $p) { store_product_card($p, $role, $viewer_id, $return_url); } ?>
                        </div>
                    </section>
                <?php endif; ?>

                <section class="rv" id="reviews" aria-labelledby="rvTitle">
                    <h2 id="rvTitle">Ratings &amp; reviews</h2>
                    <?php if ($flash_in_reviews) { store_flash(); } ?>

                    <?php if ($review_summary['count'] > 0): ?>
                        <div class="rv-top">
                            <div class="rv-score">
                                <div class="big"><?php echo number_format($review_summary['avg'], 1); ?></div>
                                <?php echo store_stars($review_summary['avg']); ?>
                                <small><?php echo $review_summary['count']; ?> verified <?php echo $review_summary['count'] === 1 ? 'review' : 'reviews'; ?></small>
                            </div>
                            <div class="rv-bars" aria-label="How many reviews gave each number of stars">
                                <?php foreach ($review_summary['dist'] as $stars => $n):
                                    $pct = $review_summary['count'] ? round($n * 100 / $review_summary['count']) : 0; ?>
                                    <div class="rv-bar">
                                        <span><?php echo $stars; ?> star<?php echo $stars > 1 ? 's' : ''; ?></span>
                                        <span class="track"><span class="fill" style="width: <?php echo $pct; ?>%"></span></span>
                                        <span><?php echo $n; ?></span>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php else: ?>
                        <p class="pd-note">No reviews yet<?php echo $can_review ? '. Be the first to share what you think!' : '.'; ?></p>
                    <?php endif; ?>

                    <?php if ($can_review): ?>
                        <form class="rv-form" id="review-form" action="review-action.php" method="POST" data-once>
                            <?php echo csrf_field(); ?>
                            <input type="hidden" name="product_id" value="<?php echo $pid; ?>">
                            <input type="hidden" name="action" value="save">
                            <h3><?php echo $own_review ? 'Edit your review' : 'Write a review'; ?></h3>
                            <fieldset class="rv-starpick">
                                <legend>Your rating</legend>
                                <?php for ($s = 5; $s >= 1; $s--): ?>
                                    <input type="radio" id="rv-star-<?php echo $s; ?>" name="rating" value="<?php echo $s; ?>" required
                                           <?php echo ($own_review && (int) $own_review['rating'] === $s) ? 'checked' : ''; ?>>
                                    <label for="rv-star-<?php echo $s; ?>" title="<?php echo $s; ?> star<?php echo $s > 1 ? 's' : ''; ?>"><i class="fas fa-star" aria-hidden="true"></i><span class="st-sr"><?php echo $s; ?> star<?php echo $s > 1 ? 's' : ''; ?></span></label>
                                <?php endfor; ?>
                            </fieldset>
                            <div class="co-field">
                                <label for="rv-title">Title <span style="font-weight:500;color:#64748b">(optional)</span></label>
                                <input class="st-input" type="text" id="rv-title" name="title" maxlength="120" placeholder="Sum it up in a few words"
                                       value="<?php echo store_e($own_review['title'] ?? ''); ?>">
                            </div>
                            <div class="co-field">
                                <label for="rv-body">Your review <span style="font-weight:500;color:#64748b">(optional)</span></label>
                                <textarea class="st-input" id="rv-body" name="body" rows="4" maxlength="2000"
                                          placeholder="What did you like or dislike? How did you use it?"><?php echo store_e($own_review['body'] ?? ''); ?></textarea>
                            </div>
                            <div class="rv-form-actions">
                                <button type="submit" class="st-btn st-btn-primary" data-busy="Saving..."><i class="fas fa-paper-plane"></i> <?php echo $own_review ? 'Update review' : 'Post review'; ?></button>
                                <span class="pd-note">Your first name and last initial are shown with your review.</span>
                            </div>
                        </form>
                        <?php if ($own_review): ?>
                            <form action="review-action.php" method="POST" data-confirm="Delete your review of this product?" style="margin-top:.5rem">
                                <?php echo csrf_field(); ?>
                                <input type="hidden" name="product_id" value="<?php echo $pid; ?>">
                                <input type="hidden" name="action" value="delete">
                                <button type="submit" class="ct-link danger"><i class="fas fa-trash-can"></i> Delete my review</button>
                            </form>
                        <?php endif; ?>
                    <?php elseif ($role === 'buyer'): ?>
                        <p class="rv-note" id="review-form"><i class="fas fa-circle-info"></i> You can review this product once an order with it has been delivered to you.</p>
                    <?php elseif ($role === 'guest'): ?>
                        <p class="rv-note"><i class="fas fa-circle-info"></i> <a href="login.php?<?php echo store_e(http_build_query(['redirect' => $return_url])); ?>">Sign in</a> to review products you bought.</p>
                    <?php endif; ?>

                    <?php if ($reviews): ?>
                        <div class="rv-list">
                            <?php foreach ($reviews as $rv):
                                $rv_name = review_display_name($rv['name'], $rv['username']); ?>
                                <article class="rv-item">
                                    <div class="rv-item-head">
                                        <span class="rv-avatar <?php echo store_category_tone($rv['user_id']); ?>" aria-hidden="true"><?php echo store_e(mb_strtoupper(mb_substr($rv_name, 0, 1))); ?></span>
                                        <span class="rv-name"><?php echo store_e($rv_name); ?></span>
                                        <span class="rv-verified"><i class="fas fa-circle-check"></i> Verified purchase</span>
                                        <?php if ((int) $rv['user_id'] === $viewer_id): ?><span class="rv-mine">Your review</span><?php endif; ?>
                                        <span class="rv-date"><?php echo date('j M Y', strtotime($rv['updated_at'] ?? $rv['created_at'])); ?><?php echo $rv['updated_at'] ? ' (edited)' : ''; ?></span>
                                    </div>
                                    <?php echo store_stars($rv['rating']); ?>
                                    <?php if (trim((string) $rv['title']) !== ''): ?><h3><?php echo store_e($rv['title']); ?></h3><?php endif; ?>
                                    <?php if (trim((string) $rv['body']) !== ''): ?><p><?php echo store_e($rv['body']); ?></p><?php endif; ?>
                                </article>
                            <?php endforeach; ?>
                        </div>
                        <?php if (!$show_all_reviews && $review_summary['count'] > count($reviews)): ?>
                            <a class="st-more rv-more" href="product.php?id=<?php echo $pid; ?>&amp;reviews=all#reviews">Show all <?php echo $review_summary['count']; ?> reviews <i class="fas fa-arrow-right"></i></a>
                        <?php endif; ?>
                    <?php endif; ?>
                </section>

                <?php if ($similar): ?>
                    <section class="st-section" aria-labelledby="similarTitle">
                        <div class="st-section-head">
                            <div>
                                <h2 id="similarTitle">You may also like</h2>
                                <p>More <?php echo store_e($product['category_name']); ?> from other stores</p>
                            </div>
                            <a class="st-more" href="product-list.php?category=<?php echo (int) $product['category_id']; ?>">See all <i class="fas fa-arrow-right"></i></a>
                        </div>
                        <div class="st-grid">
                            <?php foreach ($similar as $p) { store_product_card($p, $role, $viewer_id, $return_url); } ?>
                        </div>
                    </section>
                <?php endif; ?>

                <?php if ($more_from_store): ?>
                    <section class="st-section" aria-labelledby="storeTitle">
                        <div class="st-section-head">
                            <div>
                                <h2 id="storeTitle">More from <?php echo store_e($product['store_name']); ?></h2>
                            </div>
                            <a class="st-more" href="product-list.php?supplier=<?php echo (int) $product['supplier_id']; ?>">Visit store <i class="fas fa-arrow-right"></i></a>
                        </div>
                        <div class="st-grid">
                            <?php foreach ($more_from_store as $p) { store_product_card($p, $role, $viewer_id, $return_url); } ?>
                        </div>
                    </section>
                <?php endif; ?>

                <?php if (!empty($recently_viewed)): ?>
                    <section class="st-section" aria-labelledby="recentTitle">
                        <div class="st-section-head">
                            <div>
                                <h2 id="recentTitle">Recently viewed</h2>
                                <p>Pick up where you left off</p>
                            </div>
                            <div class="st-section-tools">
                                <?php store_rail_nav('railRecent', 'Recently viewed'); ?>
                            </div>
                        </div>
                        <?php store_product_rail('railRecent', 'Recently viewed', $recently_viewed, $role, $viewer_id, $return_url); ?>
                    </section>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </main>

    <div class="st-zoom" id="stZoom" aria-hidden="true" role="dialog" aria-label="Product photo">
        <button type="button" class="st-zoom-close" aria-label="Close"><i class="fas fa-xmark"></i></button>
        <img alt="">
    </div>

    <?php include 'includes/footer.php'; ?>
</body>
</html>
