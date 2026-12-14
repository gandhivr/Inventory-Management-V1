<?php
/**
 * Checkout (buyers): delivery address + order review, then "Place order".
 *
 * - The address form is filled in from the buyer's profile and can be saved back to it.
 * - Placing the order uses order_place() (includes/orders.php): one transaction that locks the
 *   products, checks price / stock / availability again, saves the order as "Pending",
 *   takes the items out of stock and empties the cart. Two buyers can't buy the same last item.
 * - The form has a CSRF token and can only be sent once (no double orders from a double click).
 */
session_start();
require_once 'config/database.php';
require_once 'config/email-sendgrid.php';
require_once 'includes/address-helpers.php';
require_once 'includes/store.php';
require_once 'includes/orders.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'buyer') {
    header('Location: login.php?' . http_build_query(['redirect' => 'checkout.php', 'notice' => 'Sign in to check out.']));
    exit();
}

$user_id = (int) $_SESSION['user_id'];
$role = 'buyer';
$is_post = ($_SERVER['REQUEST_METHOD'] === 'POST');
ensureOrderShippingColumns($pdo);

try {
    $items = order_cart_items($pdo, $user_id);
    $stmt = $pdo->prepare('SELECT name, username, email FROM users WHERE id = ?');
    $stmt->execute([$user_id]);
    $buyer_user = $stmt->fetch(PDO::FETCH_ASSOC) ?: ['name' => '', 'username' => '', 'email' => ''];
    $buyer_profile = getBuyerProfile($pdo, $user_id);
} catch (PDOException $e) {
    header('Location: cart.php?' . http_build_query(['error' => 'We could not open checkout. Please try again.']));
    exit();
}

if (!$items) {
    if ($is_post) {
        // Usually a second click after the order was already placed
        header('Location: buyer-orders.php?' . http_build_query(['success' => 'Your cart is empty. If you just placed an order, it is listed here.']));
    } else {
        header('Location: cart.php?' . http_build_query(['error' => 'Your cart is empty.']));
    }
    exit();
}
foreach ($items as $it) {
    if ($it['problem'] !== null) {
        header('Location: cart.php?' . http_build_query(['error' => 'Some items in your cart need your attention before checkout.']));
        exit();
    }
}

$total = 0.0;
$units = 0;
$stores = []; // items grouped by the store that ships them
foreach ($items as $it) {
    $total += $it['line_total'];
    $units += (int) $it['quantity'];
    $key = (int) $it['supplier_id'];
    if (!isset($stores[$key])) {
        $stores[$key] = ['name' => $it['store_name'], 'address' => $it['store_address'], 'items' => []];
    }
    $stores[$key]['items'][] = $it;
}
$total = round($total, 2);

/** A posted text field, trimmed (empty string when missing or not text). */
function co_post($key)
{
    return isset($_POST[$key]) && is_string($_POST[$key]) ? trim($_POST[$key]) : '';
}

$shipping_name = $is_post ? co_post('shipping_name') : trim((string) ($buyer_user['name'] ?: $buyer_user['username']));
$shipping_phone = $is_post ? co_post('shipping_phone') : $buyer_profile['phone'];
$shipping_address = $is_post ? co_post('shipping_address') : $buyer_profile['address'];
$delivery_notes = $is_post ? co_post('delivery_notes') : '';
$save_address = $is_post ? isset($_POST['save_address']) : true;

$errors = [];
$checkout_error = null;

if ($is_post) {
    if (!csrf_valid()) {
        $checkout_error = 'Your session expired. Please check your details and press "Place order" again.';
    }

    $name_len = mb_strlen($shipping_name);
    if ($name_len < 2 || $name_len > 100) {
        $errors['shipping_name'] = 'Enter the name of the person receiving the order.';
    }
    $digits = preg_replace('/\D/', '', $shipping_phone);
    if (!preg_match('/^[0-9+\-\s()]+$/', $shipping_phone) || strlen($digits) < 10 || strlen($digits) > 15) {
        $errors['shipping_phone'] = 'Enter a phone number with 10 to 15 digits, for example 98765 43210.';
    }
    $addr_len = mb_strlen($shipping_address);
    if ($addr_len < 10 || $addr_len > 500) {
        $errors['shipping_address'] = 'Enter the full address: house / flat, street, area, city and PIN code.';
    }
    if (mb_strlen($delivery_notes) > 300) {
        $errors['delivery_notes'] = 'Please keep delivery instructions under 300 characters.';
    }

    if (!$checkout_error && !$errors) {
        $result = order_place($pdo, $user_id, [
            'name' => $shipping_name,
            'phone' => $shipping_phone,
            'address' => $shipping_address,
            'notes' => $delivery_notes,
        ]);

        if (!$result['ok']) {
            if (in_array($result['code'], ['empty', 'changed'], true)) {
                // The cart changed (sold out, removed...): show the cart so the buyer can see what
                header('Location: cart.php?' . http_build_query(['error' => $result['error']]));
                exit();
            }
            $checkout_error = $result['error'];
        } else {
            $order_id = $result['order_id'];

            // Remember the address for next time (never blocks the order)
            if ($save_address || $buyer_profile['address'] === '') {
                try {
                    saveBuyerProfile($pdo, $user_id, $shipping_address, $shipping_phone);
                } catch (PDOException $e) {
                    error_log('checkout: could not save buyer address: ' . $e->getMessage());
                }
            }

            // Emails to the buyer, the admin and each seller (skipped when email isn't set up)
            try {
                $order_details = [
                    'buyer_name' => $buyer_user['name'] ?: $buyer_user['username'],
                    'buyer_email' => $buyer_user['email'],
                    'shipping_name' => $shipping_name,
                    'shipping_phone' => $shipping_phone,
                    'shipping_address' => $shipping_address,
                    'delivery_notes' => $delivery_notes,
                    'total_amount' => $result['total'],
                    'items' => [],
                ];
                $supplier_items = [];
                foreach ($result['items'] as $line) {
                    $row = ['name' => $line['name'], 'quantity' => $line['quantity'], 'price' => $line['price']];
                    $order_details['items'][] = $row;
                    $supplier_items[$line['supplier_id']][] = $row;
                }
                sendOrderConfirmationToBuyer($order_id, $order_details);
                sendOrderNotificationToAdmin($order_id, $order_details);
                foreach ($supplier_items as $supplier_id => $rows) {
                    sendOrderNotificationToSupplier($order_id, $supplier_id, $rows, $order_details);
                }
            } catch (Throwable $e) {
                error_log('Email notification error: ' . $e->getMessage());
            }

            header('Location: order-success.php?order_id=' . $order_id);
            exit();
        }
    }
}

$footer_categories = store_categories($pdo);

/** Inline error text under a field. */
function co_error(array $errors, $field)
{
    if (isset($errors[$field])) {
        echo '<span class="co-hint" style="color:#b91c1c;font-weight:600" id="' . $field . '-err"><i class="fas fa-circle-exclamation"></i> ' . store_e($errors[$field]) . '</span>';
    }
}
/** aria attributes for a field that has an error. */
function co_invalid(array $errors, $field)
{
    return isset($errors[$field]) ? ' aria-invalid="true" aria-describedby="' . $field . '-err" style="border-color:#f87171"' : '';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Checkout - ProStock</title>
    <?php store_head_assets(); ?>
</head>
<body class="st-page">
    <a class="st-skip" href="#main">Skip to content</a>
    <?php include 'includes/navbar.php'; ?>

    <main id="main" class="st-main">
        <div class="st-container">
            <ol class="co-steps" aria-label="Checkout steps">
                <li class="done"><span class="num"><i class="fas fa-check"></i></span> <a href="cart.php">Cart</a></li>
                <li class="now" aria-current="step"><span class="num">2</span> Delivery</li>
                <li><span class="num">3</span> Done</li>
            </ol>

            <div class="st-page-head">
                <div>
                    <h1>Checkout</h1>
                    <p>Check where your order should go, then place it.</p>
                </div>
                <a href="cart.php" class="st-btn st-btn-outline"><i class="fas fa-arrow-left"></i> Back to cart</a>
            </div>

            <?php if ($checkout_error): ?>
                <div class="st-alert st-alert-error" role="alert"><i class="fas fa-circle-exclamation"></i><span><?php echo store_e($checkout_error); ?></span></div>
            <?php elseif ($errors): ?>
                <div class="st-alert st-alert-error" role="alert"><i class="fas fa-circle-exclamation"></i><span>Please correct the highlighted fields.</span></div>
            <?php endif; ?>

            <form method="POST" action="checkout.php" data-once novalidate>
                <?php echo csrf_field(); ?>
                <div class="co-layout">
                    <div>
                        <section class="st-card co-card" aria-labelledby="addrTitle">
                            <h2 id="addrTitle"><span class="n">1</span> Delivery address</h2>
                            <?php if ($buyer_profile['address'] === '' && !$is_post): ?>
                                <div class="st-alert st-alert-info"><i class="fas fa-circle-info"></i><span>No saved address yet. Enter it below and we'll remember it for next time.</span></div>
                            <?php endif; ?>
                            <div class="co-grid">
                                <div class="co-field">
                                    <label for="shipping_name">Full name of receiver</label>
                                    <input class="st-input" type="text" id="shipping_name" name="shipping_name" maxlength="100" autocomplete="name" required
                                           value="<?php echo store_e($shipping_name); ?>"<?php echo co_invalid($errors, 'shipping_name'); ?>>
                                    <?php co_error($errors, 'shipping_name'); ?>
                                </div>
                                <div class="co-field">
                                    <label for="shipping_phone">Phone number</label>
                                    <input class="st-input" type="tel" id="shipping_phone" name="shipping_phone" maxlength="20" autocomplete="tel" inputmode="tel" required
                                           placeholder="e.g. 98765 43210" value="<?php echo store_e($shipping_phone); ?>"<?php echo co_invalid($errors, 'shipping_phone'); ?>>
                                    <?php co_error($errors, 'shipping_phone'); ?>
                                    <?php if (!isset($errors['shipping_phone'])): ?><span class="co-hint">The courier calls this number if needed.</span><?php endif; ?>
                                </div>
                                <div class="co-field full">
                                    <label for="shipping_address">Full address</label>
                                    <textarea class="st-input" id="shipping_address" name="shipping_address" rows="3" maxlength="500" autocomplete="street-address" required
                                              placeholder="House / flat no., building, street, area, city, state, PIN code"<?php echo co_invalid($errors, 'shipping_address'); ?>><?php echo store_e($shipping_address); ?></textarea>
                                    <?php co_error($errors, 'shipping_address'); ?>
                                </div>
                                <div class="co-field full">
                                    <label for="delivery_notes">Delivery instructions <span style="font-weight:500;color:#64748b">(optional)</span></label>
                                    <input class="st-input" type="text" id="delivery_notes" name="delivery_notes" maxlength="300"
                                           placeholder="e.g. Call when you arrive, leave at reception" value="<?php echo store_e($delivery_notes); ?>"<?php echo co_invalid($errors, 'delivery_notes'); ?>>
                                    <?php co_error($errors, 'delivery_notes'); ?>
                                </div>
                                <label class="st-check co-field full">
                                    <input type="checkbox" name="save_address" value="1" <?php echo $save_address ? 'checked' : ''; ?>>
                                    <span>Save this address and phone number to my profile</span>
                                </label>
                            </div>
                        </section>

                        <section class="st-card co-card" aria-labelledby="payTitle">
                            <h2 id="payTitle"><span class="n">2</span> Payment</h2>
                            <div class="co-pay">
                                <i class="fas fa-money-bill-wave" aria-hidden="true"></i>
                                <div>
                                    <strong>Pay on delivery</strong>
                                    <span>No online payment is taken. You pay when your order arrives.</span>
                                </div>
                            </div>
                        </section>

                        <section class="st-card co-card" aria-labelledby="itemsTitle">
                            <h2 id="itemsTitle"><span class="n">3</span> Review items (<?php echo $units; ?>)</h2>
                            <?php foreach ($stores as $store): ?>
                                <div class="co-store">
                                    <div class="co-store-name"><i class="fas fa-store"></i> Ships from <?php echo store_e($store['name']); ?><?php if (!empty($store['address'])): ?> &middot; <span style="text-transform:none;letter-spacing:0;font-weight:500"><?php echo store_e($store['address']); ?></span><?php endif; ?></div>
                                    <?php foreach ($store['items'] as $it): $img = store_image($it['image'], true); ?>
                                        <div class="co-line">
                                            <span class="co-thumb"><?php if ($img): ?><img src="<?php echo store_e($img); ?>" alt="" loading="lazy" width="480" height="360"><?php else: ?><i class="fas fa-box-open"></i><?php endif; ?></span>
                                            <div>
                                                <div class="nm"><?php echo store_e($it['name']); ?></div>
                                                <small><?php echo (int) $it['quantity']; ?> &times; <?php echo store_money($it['price']); ?></small>
                                            </div>
                                            <span class="amt"><?php echo store_money($it['line_total']); ?></span>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endforeach; ?>
                        </section>
                    </div>

                    <aside class="ct-summary st-card" aria-labelledby="totalTitle">
                        <h2 id="totalTitle">Order total</h2>
                        <div class="ct-row"><span>Items (<?php echo $units; ?>)</span><span><?php echo store_money($total); ?></span></div>
                        <div class="ct-row"><span>Delivery</span><span class="ct-free">Free</span></div>
                        <div class="ct-row total"><span>To pay on delivery</span><span><?php echo store_money($total); ?></span></div>
                        <button type="submit" class="st-btn st-btn-success st-btn-lg st-btn-block" data-busy="Placing your order...">
                            <i class="fas fa-check"></i> Place order
                        </button>
                        <p class="co-note">You can cancel for free while the order is still pending.</p>
                        <ul class="ct-assure">
                            <li><i class="fas fa-boxes-stacked"></i>Stock is checked again and reserved when you place the order</li>
                            <li><i class="fas fa-truck-fast"></i>Follow every step in My Orders</li>
                        </ul>
                    </aside>
                </div>
            </form>
        </div>
    </main>

    <?php include 'includes/footer.php'; ?>
</body>
</html>
