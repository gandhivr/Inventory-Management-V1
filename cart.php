<?php
/**
 * Shopping cart (buyers)
 * - Each item: photo, store, price, a quantity stepper that saves straight away,
 *   "Save for later" (moves it to the wishlist) and "Remove".
 * - Items that can't be ordered any more (removed by the seller, sold out, or more than the stock)
 *   are highlighted, and checkout stays locked until they are fixed.
 * - All buttons that change something are POST forms with a CSRF token.
 */
session_start();
require_once 'config/database.php';
require_once 'includes/store.php';
require_once 'includes/orders.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'buyer') {
    header('Location: login.php?' . http_build_query(['redirect' => 'cart.php', 'notice' => 'Sign in to see your cart.']));
    exit();
}

$user_id = (int) $_SESSION['user_id'];
$role = 'buyer';
store_wishlist_ids($pdo, $user_id);

$load_error = false;
try {
    $items = order_cart_items($pdo, $user_id);
} catch (PDOException $e) {
    $items = [];
    $load_error = true;
}

$subtotal = 0.0;
$units = 0;
$problems = 0;
foreach ($items as $it) {
    if ($it['problem'] === null) {
        $subtotal += $it['line_total'];
        $units += (int) $it['quantity'];
    } else {
        $problems++;
    }
}

// "You might also like": products from the same categories as the cart (or the newest ones), not already in it
$suggest = [];
try {
    $in_cart = array_map('intval', array_column($items, 'product_id'));
    $where = STORE_VISIBLE_SQL . ' AND p.stock_quantity > 0';
    if ($in_cart) {
        $where .= ' AND p.id NOT IN (' . implode(',', $in_cart) . ')';
        $cats = $pdo->query('SELECT DISTINCT category_id FROM products WHERE category_id IS NOT NULL AND id IN (' . implode(',', $in_cart) . ')')
                    ->fetchAll(PDO::FETCH_COLUMN);
        if ($cats) {
            $where .= ' AND p.category_id IN (' . implode(',', array_map('intval', $cats)) . ')';
        }
    }
    $suggest = $pdo->query(store_product_sql() . " WHERE $where ORDER BY p.created_at DESC, p.id DESC LIMIT 4")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $suggest = [];
}

$footer_categories = store_categories($pdo);
$item_word = count($items) === 1 ? 'item' : 'items';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Your cart - ProStock</title>
    <?php store_head_assets(); ?>
</head>
<body class="st-page">
    <a class="st-skip" href="#main">Skip to content</a>
    <?php include 'includes/navbar.php'; ?>

    <main id="main" class="st-main">
        <div class="st-container">
            <ol class="co-steps" aria-label="Checkout steps">
                <li class="now" aria-current="step"><span class="num">1</span> Cart</li>
                <li><span class="num">2</span> Delivery</li>
                <li><span class="num">3</span> Done</li>
            </ol>

            <div class="st-page-head">
                <div>
                    <h1>Your cart</h1>
                    <?php if ($items): ?>
                        <p><?php echo count($items) . ' ' . $item_word; ?> &middot; <?php echo store_money($subtotal); ?></p>
                    <?php endif; ?>
                </div>
                <a href="product-list.php" class="st-btn st-btn-outline"><i class="fas fa-arrow-left"></i> Continue shopping</a>
            </div>

            <?php store_flash(); ?>
            <?php if ($load_error): ?>
                <div class="st-alert st-alert-error" role="alert"><i class="fas fa-circle-exclamation"></i><span>We couldn't load your cart. Please refresh the page.</span></div>
            <?php endif; ?>

            <?php if (!$items): ?>
                <div class="st-empty">
                    <i class="fas fa-cart-shopping"></i>
                    <h2>Your cart is empty</h2>
                    <p>Find something you like and tap "Add". It will wait for you here.</p>
                    <div class="st-empty-actions">
                        <a href="product-list.php" class="st-btn st-btn-primary"><i class="fas fa-store"></i> Browse products</a>
                        <a href="wishlist.php" class="st-btn st-btn-outline"><i class="far fa-heart"></i> Your wishlist</a>
                    </div>
                </div>
            <?php else: ?>
                <div class="ct-layout">
                    <section class="ct-list" aria-label="Items in your cart">
                        <div class="ct-list-head">
                            <strong><?php echo count($items) . ' ' . $item_word; ?></strong>
                            <span>Price</span>
                        </div>

                        <?php foreach ($items as $it):
                            $pid = (int) $it['product_id'];
                            $img = store_image($it['image'], true);
                            $unavailable = ($it['problem'] === 'unavailable');
                            $stock = (int) $it['stock_quantity'];
                            $stock_info = store_stock($stock);
                            $classes = 'ct-item' . ($it['problem'] ? ' has-problem' : '') . ($unavailable ? ' is-unavailable' : '');
                        ?>
                            <article class="<?php echo $classes; ?>">
                                <?php if ($unavailable): ?>
                                    <span class="ct-thumb"><?php if ($img): ?><img src="<?php echo store_e($img); ?>" alt="" loading="lazy" width="480" height="360"><?php else: ?><span class="pcard-noimg"><i class="fas fa-box-open"></i></span><?php endif; ?></span>
                                <?php else: ?>
                                    <a class="ct-thumb" href="product.php?id=<?php echo $pid; ?>" tabindex="-1" aria-hidden="true"><?php if ($img): ?><img src="<?php echo store_e($img); ?>" alt="" loading="lazy" width="480" height="360"><?php else: ?><span class="pcard-noimg"><i class="fas fa-box-open"></i></span><?php endif; ?></a>
                                <?php endif; ?>

                                <div>
                                    <?php if ($unavailable): ?>
                                        <span class="ct-name"><?php echo store_e($it['name']); ?></span>
                                    <?php else: ?>
                                        <a class="ct-name" href="product.php?id=<?php echo $pid; ?>"><?php echo store_e($it['name']); ?></a>
                                    <?php endif; ?>
                                    <span class="ct-store"><i class="fas fa-store"></i> <?php echo store_e($it['store_name']); ?></span>
                                    <span class="ct-unit"><?php echo store_money($it['price']); ?> each<?php if (!$it['problem']): ?> &middot; <?php echo store_e($stock_info['label']); ?><?php endif; ?></span>

                                    <?php if ($it['problem']): ?>
                                        <p class="ct-problem"><i class="fas fa-triangle-exclamation"></i> <?php echo store_e(order_problem_text($it)); ?></p>
                                    <?php endif; ?>

                                    <div class="ct-controls">
                                        <?php if (!$unavailable && $stock > 0): ?>
                                            <form action="update-cart.php" method="POST">
                                                <?php echo csrf_field(); ?>
                                                <input type="hidden" name="cart_id" value="<?php echo (int) $it['cart_id']; ?>">
                                                <div class="qty qty-sm" data-qty data-qty-submit>
                                                    <button type="button" data-step="-1" aria-label="One less">&minus;</button>
                                                    <input type="number" name="quantity" value="<?php echo (int) $it['quantity']; ?>" min="1"
                                                           max="<?php echo max(1, min(99, $stock)); ?>" inputmode="numeric" aria-label="Quantity of <?php echo store_e($it['name']); ?>">
                                                    <button type="button" data-step="1" aria-label="One more">+</button>
                                                </div>
                                                <noscript><button type="submit" class="ct-link"><i class="fas fa-rotate"></i> Update</button></noscript>
                                            </form>
                                        <?php endif; ?>
                                        <?php if (!$unavailable): ?>
                                            <form action="wishlist-toggle.php" method="POST">
                                                <?php echo csrf_field(); ?>
                                                <input type="hidden" name="product_id" value="<?php echo $pid; ?>">
                                                <input type="hidden" name="action" value="add">
                                                <input type="hidden" name="move_cart_id" value="<?php echo (int) $it['cart_id']; ?>">
                                                <input type="hidden" name="return" value="cart.php">
                                                <button type="submit" class="ct-link"><i class="far fa-heart"></i> Save for later</button>
                                            </form>
                                        <?php endif; ?>
                                        <form action="remove-from-cart.php" method="POST">
                                            <?php echo csrf_field(); ?>
                                            <input type="hidden" name="cart_id" value="<?php echo (int) $it['cart_id']; ?>">
                                            <button type="submit" class="ct-link danger"><i class="fas fa-trash-can"></i> Remove</button>
                                        </form>
                                    </div>
                                </div>

                                <div class="ct-price">
                                    <?php echo store_money($it['line_total']); ?>
                                    <small><?php echo (int) $it['quantity']; ?> &times; <?php echo store_money($it['price']); ?></small>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </section>

                    <aside class="ct-summary st-card" aria-labelledby="sumTitle">
                        <h2 id="sumTitle">Order summary</h2>
                        <div class="ct-row"><span>Items (<?php echo $units; ?>)</span><span><?php echo store_money($subtotal); ?></span></div>
                        <div class="ct-row"><span>Delivery</span><span class="ct-free">Free</span></div>
                        <div class="ct-row total"><span>Total</span><span><?php echo store_money($subtotal); ?></span></div>

                        <?php if ($problems > 0): ?>
                            <p class="ct-blocked"><i class="fas fa-circle-info"></i> Please fix the highlighted <?php echo $problems === 1 ? 'item' : 'items'; ?> to continue.</p>
                            <button type="button" class="st-btn st-btn-primary st-btn-lg st-btn-block" disabled><i class="fas fa-lock"></i> Proceed to checkout</button>
                        <?php else: ?>
                            <a href="checkout.php" class="st-btn st-btn-primary st-btn-lg st-btn-block"><i class="fas fa-lock"></i> Proceed to checkout</a>
                        <?php endif; ?>
                        <a href="product-list.php" class="st-btn st-btn-ghost st-btn-block">Continue shopping</a>

                        <ul class="ct-assure">
                            <li><i class="fas fa-money-bill-wave"></i>No online payment: you pay when it is delivered</li>
                            <li><i class="fas fa-rotate-left"></i>Cancel for free while your order is pending</li>
                            <li><i class="fas fa-boxes-stacked"></i>Stock is reserved for you when you place the order</li>
                        </ul>
                    </aside>
                </div>
            <?php endif; ?>

            <?php if ($suggest): ?>
                <section class="st-section" aria-labelledby="suggestTitle">
                    <div class="st-section-head">
                        <div>
                            <h2 id="suggestTitle">You might also like</h2>
                            <p><?php echo $items ? 'Picked from the same categories as your cart' : 'New in the shop'; ?></p>
                        </div>
                        <a class="st-more" href="product-list.php">See all <i class="fas fa-arrow-right"></i></a>
                    </div>
                    <div class="st-grid">
                        <?php foreach ($suggest as $p) { store_product_card($p, $role, $user_id, 'cart.php'); } ?>
                    </div>
                </section>
            <?php endif; ?>
        </div>
    </main>

    <?php include 'includes/footer.php'; ?>
</body>
</html>
