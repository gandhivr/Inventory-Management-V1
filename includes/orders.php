<?php
require_once __DIR__ . '/store.php'; // STORE_VISIBLE_SQL: what may be sold

/**
 * Order rules
 * -----------
 * Shared by checkout, the buyer's "Cancel order" button, the seller / admin status updates and
 * the order pages. Keeping the rules in one place means stock always matches the orders:
 *
 *  - Placing an order takes the items out of stock. The products are locked while this happens,
 *    so two buyers can never both buy the last item (no overselling).
 *  - Cancelling an order puts its items back into stock.
 *  - Re-opening a cancelled order takes the items out again, but only if there is still enough stock.
 *  - Every status change is written to order_status_history, which the tracking timeline shows.
 *
 * New orders start as 'pending' (waiting for the seller), not 'completed'.
 */

if (!defined('ORDER_FLOW')) {
    // The normal journey of an order, in order. 'cancelled' can happen at any point before delivery.
    define('ORDER_FLOW', ['pending', 'processing', 'shipped', 'completed']);
}

/** All values the orders.status column accepts. */
function order_statuses()
{
    return ['pending', 'processing', 'shipped', 'completed', 'cancelled'];
}

/**
 * How a status is shown to buyers: label, short text, icon and colour class.
 * 'completed' is shown as "Delivered" because that is what it means for the buyer.
 */
function order_status_info($status)
{
    $map = [
        'pending'    => ['label' => 'Order placed', 'badge' => 'Pending',    'icon' => 'fa-receipt',         'help' => 'Waiting for the seller to confirm your order.'],
        'processing' => ['label' => 'Processing',   'badge' => 'Processing', 'icon' => 'fa-box',             'help' => 'The seller is packing your order.'],
        'shipped'    => ['label' => 'Shipped',      'badge' => 'Shipped',    'icon' => 'fa-truck-fast',      'help' => 'Your order is on its way.'],
        'completed'  => ['label' => 'Delivered',    'badge' => 'Delivered',  'icon' => 'fa-circle-check',    'help' => 'Your order was delivered.'],
        'cancelled'  => ['label' => 'Cancelled',    'badge' => 'Cancelled',  'icon' => 'fa-ban',             'help' => 'This order was cancelled. Its items went back into stock.'],
    ];
    $key = isset($map[$status]) ? $status : 'pending';
    return $map[$key] + ['key' => $key];
}

/** Coloured status pill for buyer-facing pages. */
function order_status_badge($status)
{
    $info = order_status_info($status);
    return '<span class="st-status st-status-' . $info['key'] . '"><i class="fas ' . $info['icon'] . '" aria-hidden="true"></i> '
        . htmlspecialchars($info['badge'], ENT_QUOTES, 'UTF-8') . '</span>';
}

/** A buyer may cancel an order only while the seller hasn't started on it. */
function order_buyer_can_cancel($status)
{
    return $status === 'pending';
}

/**
 * Write one line to the order's history. Never stops the main action: if the history table
 * is missing (migration not run yet) the order still goes through.
 */
function order_log_status(PDO $pdo, $order_id, $status, $user_id = null, $note = '')
{
    try {
        $pdo->prepare('INSERT INTO order_status_history (order_id, status, changed_by, note) VALUES (?, ?, ?, ?)')
            ->execute([(int) $order_id, $status, $user_id ? (int) $user_id : null, mb_substr((string) $note, 0, 255)]);
    } catch (PDOException $e) {
        error_log('order_log_status: ' . $e->getMessage());
    }
}

/**
 * The buyer's cart with everything the cart and checkout pages need.
 * Each row gets 'problem': null when it can be ordered, otherwise
 *   'unavailable' (product removed or seller account not active), 'soldout', or 'stock' (asks for more than is left).
 */
function order_cart_items(PDO $pdo, $user_id)
{
    $stmt = $pdo->prepare("
        SELECT c.id AS cart_id, c.quantity, p.id AS product_id, p.name, p.price, p.image,
               COALESCE(p.stock_quantity, 0) AS stock_quantity, p.supplier_id,
               (CASE WHEN " . STORE_VISIBLE_SQL . " THEN 1 ELSE 0 END) AS for_sale,
               COALESCE(NULLIF(sp.company_name, ''), u.username) AS store_name,
               sp.address AS store_address
        FROM cart c
        JOIN products p ON p.id = c.product_id
        JOIN users u ON u.id = p.supplier_id
        LEFT JOIN supplier_profile sp ON sp.user_id = u.id
        WHERE c.user_id = ?
        ORDER BY c.created_at DESC, c.id DESC
    ");
    $stmt->execute([(int) $user_id]);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($items as &$item) {
        $stock = (int) $item['stock_quantity'];
        if ((int) $item['for_sale'] !== 1) { // removed, hidden, seller inactive or not approved
            $item['problem'] = 'unavailable';
        } elseif ($stock <= 0) {
            $item['problem'] = 'soldout';
        } elseif ((int) $item['quantity'] > $stock) {
            $item['problem'] = 'stock';
        } else {
            $item['problem'] = null;
        }
        $item['line_total'] = round((float) $item['price'] * (int) $item['quantity'], 2);
    }
    unset($item);
    return $items;
}

/** Short shopper-friendly text for a cart problem. */
function order_problem_text(array $item)
{
    switch ($item['problem']) {
        case 'unavailable':
            return 'No longer available. Please remove it to continue.';
        case 'soldout':
            return 'Sold out. Remove it or save it for later.';
        case 'stock':
            return 'Only ' . (int) $item['stock_quantity'] . ' left. Lower the quantity to continue.';
    }
    return '';
}

/**
 * Turn the buyer's cart into an order, all in one database transaction:
 *  1. lock the cart rows and the products (SELECT ... FOR UPDATE), so a second checkout at the
 *     same moment waits instead of selling the same stock twice;
 *  2. read price, stock and availability again at that moment;
 *  3. save the order as 'pending' with the delivery address, save its items, take them out of stock
 *     (UPDATE ... WHERE stock_quantity >= quantity, a second safety net), empty the cart, log "Order placed".
 * If anything is wrong nothing is saved.
 *
 * $shipping: ['name' => ..., 'phone' => ..., 'address' => ..., 'notes' => ...]
 * Returns ['ok' => true, 'order_id' => int, 'total' => float, 'items' => [[name, quantity, price, supplier_id], ...]]
 *      or ['ok' => false, 'code' => empty|changed|failed, 'error' => message for the buyer].
 */
function order_place(PDO $pdo, $user_id, array $shipping)
{
    $user_id = (int) $user_id;
    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare('SELECT product_id, quantity FROM cart WHERE user_id = ? ORDER BY product_id FOR UPDATE');
        $stmt->execute([$user_id]);
        $wanted = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $pid = (int) $row['product_id'];
            $wanted[$pid] = ($wanted[$pid] ?? 0) + max(0, (int) $row['quantity']);
        }
        $wanted = array_filter($wanted);
        if (!$wanted) {
            $pdo->rollBack();
            return ['ok' => false, 'code' => 'empty', 'error' => 'Your cart is empty.'];
        }

        // Lock the products in id order (same order for every buyer, so two checkouts can't deadlock)
        $ids = array_keys($wanted);
        sort($ids);
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("SELECT p.id, p.name, p.price, COALESCE(p.stock_quantity, 0) AS stock_quantity, p.supplier_id,
                                      (CASE WHEN " . STORE_VISIBLE_SQL . " THEN 1 ELSE 0 END) AS for_sale
                               FROM products p JOIN users u ON u.id = p.supplier_id
                               WHERE p.id IN ($marks) ORDER BY p.id FOR UPDATE");
        $stmt->execute($ids);
        $products = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $products[(int) $p['id']] = $p;
        }

        $problems = [];
        $lines = [];
        $total = 0.0;
        foreach ($wanted as $pid => $qty) {
            $p = $products[$pid] ?? null;
            if (!$p || (int) $p['for_sale'] !== 1) {
                $problems[] = ($p['name'] ?? 'An item') . ' is no longer available';
                continue;
            }
            if ($qty > (int) $p['stock_quantity']) {
                $left = max(0, (int) $p['stock_quantity']);
                $problems[] = $p['name'] . ($left > 0 ? " (only $left left)" : ' (sold out)');
                continue;
            }
            $lines[] = ['product_id' => $pid, 'name' => $p['name'], 'quantity' => $qty,
                        'price' => (float) $p['price'], 'supplier_id' => (int) $p['supplier_id']];
            $total += round((float) $p['price'] * $qty, 2);
        }
        if ($problems) {
            $pdo->rollBack();
            return ['ok' => false, 'code' => 'changed', 'error' => 'Some items in your cart changed: ' . implode('; ', $problems) . '. Please check your cart.'];
        }
        $total = round($total, 2);

        $stmt = $pdo->prepare("INSERT INTO orders (user_id, total_amount, status, shipping_name, shipping_phone, shipping_address, delivery_notes)
                               VALUES (?, ?, 'pending', ?, ?, ?, ?)");
        $stmt->execute([$user_id, $total, $shipping['name'], $shipping['phone'], $shipping['address'], $shipping['notes']]);
        $order_id = (int) $pdo->lastInsertId();

        $add_item = $pdo->prepare('INSERT INTO order_items (order_id, product_id, quantity, price) VALUES (?, ?, ?, ?)');
        $take = $pdo->prepare('UPDATE products SET stock_quantity = stock_quantity - ? WHERE id = ? AND stock_quantity >= ?');
        foreach ($lines as $line) {
            $add_item->execute([$order_id, $line['product_id'], $line['quantity'], $line['price']]);
            $take->execute([$line['quantity'], $line['product_id'], $line['quantity']]);
            if ($take->rowCount() !== 1) {
                throw new RuntimeException('Stock changed for product ' . $line['product_id']);
            }
        }

        $pdo->prepare('DELETE FROM cart WHERE user_id = ?')->execute([$user_id]);
        order_log_status($pdo, $order_id, 'pending', $user_id, 'Order placed');

        $pdo->commit();
        return ['ok' => true, 'order_id' => $order_id, 'total' => $total, 'items' => $lines];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('order_place failed: ' . $e->getMessage());
        return ['ok' => false, 'code' => 'failed', 'error' => 'We could not place your order. Your cart is unchanged. Please try again.'];
    }
}

/** Put every item of an order back into stock (used when the order is cancelled). */
function order_restock(PDO $pdo, $order_id)
{
    $pdo->prepare("UPDATE products p
                   JOIN (SELECT product_id, SUM(quantity) AS qty FROM order_items WHERE order_id = ? GROUP BY product_id) oi
                     ON oi.product_id = p.id
                   SET p.stock_quantity = COALESCE(p.stock_quantity, 0) + oi.qty")
        ->execute([(int) $order_id]);
}

/**
 * Take an order's items out of stock again (used when a cancelled order is re-opened).
 * Returns the names of products that don't have enough stock; an empty array means it worked.
 * The caller must roll back when the list is not empty.
 */
function order_take_stock(PDO $pdo, $order_id)
{
    $stmt = $pdo->prepare('SELECT oi.product_id, SUM(oi.quantity) AS qty, MAX(p.name) AS name
                           FROM order_items oi JOIN products p ON p.id = oi.product_id
                           WHERE oi.order_id = ? GROUP BY oi.product_id ORDER BY oi.product_id');
    $stmt->execute([(int) $order_id]);
    $take = $pdo->prepare('UPDATE products SET stock_quantity = stock_quantity - ? WHERE id = ? AND stock_quantity >= ?');
    $short = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $qty = (int) $row['qty'];
        if ($qty <= 0) {
            continue;
        }
        $take->execute([$qty, (int) $row['product_id'], $qty]);
        if ($take->rowCount() !== 1) {
            $short[] = $row['name'];
        }
    }
    return $short;
}

/**
 * Change an order's status and keep stock right:
 *  - to 'cancelled' (from any other status): the items go back into stock;
 *  - from 'cancelled' to any other status: the items are taken out again (refused if stock is too low).
 * Works on its own, or inside a transaction the caller already started
 * (then the caller must roll back when this returns false).
 * Returns [true|false, message].
 */
function order_change_status(PDO $pdo, $order_id, $new_status, $actor_id = null, $note = '')
{
    if (!in_array($new_status, order_statuses(), true)) {
        return [false, 'Invalid status.'];
    }
    $own = !$pdo->inTransaction();
    try {
        if ($own) {
            $pdo->beginTransaction();
        }
        $stmt = $pdo->prepare('SELECT id, status FROM orders WHERE id = ? FOR UPDATE');
        $stmt->execute([(int) $order_id]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$order) {
            if ($own) {
                $pdo->rollBack();
            }
            return [false, 'Order not found.'];
        }

        $old = (string) ($order['status'] ?? '');
        if ($old === $new_status) {
            if ($own) {
                $pdo->commit();
            }
            return [true, 'The order was already ' . order_status_info($new_status)['badge'] . '.'];
        }

        if ($new_status === 'cancelled') {
            order_restock($pdo, $order_id);
        } elseif ($old === 'cancelled') {
            $short = order_take_stock($pdo, $order_id);
            if ($short) {
                if ($own) {
                    $pdo->rollBack();
                }
                return [false, 'Not enough stock to re-open this order: ' . implode(', ', $short) . '.'];
            }
        }

        $pdo->prepare('UPDATE orders SET status = ? WHERE id = ?')->execute([$new_status, (int) $order_id]);
        order_log_status($pdo, $order_id, $new_status, $actor_id, $note);

        if ($own) {
            $pdo->commit();
        }
        $msg = 'Order status changed to ' . ucfirst($new_status) . '.';
        if ($new_status === 'cancelled') {
            $msg .= ' The items went back into stock.';
        } elseif ($old === 'cancelled') {
            $msg .= ' The items were taken out of stock again.';
        }
        return [true, $msg];
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('order_change_status failed: ' . $e->getMessage());
        return [false, 'The status could not be changed. Please try again.'];
    }
}

/**
 * Buyer cancels their own order. Allowed only while it is still pending.
 * Returns [true|false, message].
 */
function order_buyer_cancel(PDO $pdo, $order_id, $buyer_id)
{
    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT status FROM orders WHERE id = ? AND user_id = ? FOR UPDATE');
        $stmt->execute([(int) $order_id, (int) $buyer_id]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$order) {
            $pdo->rollBack();
            return [false, 'Order not found.'];
        }
        if (!order_buyer_can_cancel($order['status'])) {
            $pdo->rollBack();
            $info = order_status_info($order['status']);
            return [false, 'This order can no longer be cancelled (it is ' . strtolower($info['badge']) . ').'];
        }
        [$ok, $msg] = order_change_status($pdo, $order_id, 'cancelled', $buyer_id, 'Cancelled by buyer');
        if (!$ok) {
            $pdo->rollBack();
            return [false, $msg];
        }
        $pdo->commit();
        return [true, 'Order #' . (int) $order_id . ' was cancelled.'];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('order_buyer_cancel failed: ' . $e->getMessage());
        return [false, 'The order could not be cancelled. Please try again.'];
    }
}

/**
 * Steps for the tracking timeline: Order placed -> Processing -> Shipped -> Delivered (+ Cancelled).
 * Each step: ['key', 'label', 'icon', 'state' => done|current|todo|cancelled, 'time' => datetime or null].
 * Times come from order_status_history; older orders may not have a time for every step.
 */
function order_timeline(PDO $pdo, array $order)
{
    $history = [];
    try {
        $stmt = $pdo->prepare('SELECT status, note, created_at FROM order_status_history WHERE order_id = ? ORDER BY created_at, id');
        $stmt->execute([(int) $order['id']]);
        $history = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        $history = [];
    }
    $times = [];
    foreach ($history as $h) {
        $times[$h['status']] = $h['created_at'];
    }

    $status = in_array($order['status'] ?? '', order_statuses(), true) ? $order['status'] : 'pending';
    $cancelled = ($status === 'cancelled');
    $reached = $status;
    if ($cancelled) {
        // how far the order got before it was cancelled
        $reached = 'pending';
        foreach ($history as $h) {
            if (in_array($h['status'], ORDER_FLOW, true)) {
                $reached = $h['status'];
            }
        }
    }
    $reached_index = array_search($reached, ORDER_FLOW, true);

    $steps = [];
    foreach (ORDER_FLOW as $i => $key) {
        $info = order_status_info($key);
        if ($i < $reached_index || ($i === $reached_index && ($cancelled || $key === 'completed'))) {
            $state = 'done';
        } elseif ($i === $reached_index) {
            $state = 'current';
        } else {
            $state = 'todo';
        }
        if ($cancelled && $i > $reached_index) {
            continue; // a cancelled order doesn't show the steps it never reached
        }
        $time = $times[$key] ?? ($key === 'pending' ? ($order['created_at'] ?? null) : null);
        $steps[] = ['key' => $key, 'label' => $info['label'], 'icon' => $info['icon'], 'state' => $state,
                    'time' => $state === 'todo' ? null : $time];
    }
    if ($cancelled) {
        $steps[] = ['key' => 'cancelled', 'label' => 'Cancelled', 'icon' => 'fa-ban', 'state' => 'cancelled',
                    'time' => $times['cancelled'] ?? null];
    }
    return ['status' => $status, 'cancelled' => $cancelled, 'steps' => $steps, 'history' => $history];
}

/** HTML for the tracking timeline (styles in css/store.css, .st-track). */
function order_render_timeline(array $timeline, $compact = false)
{
    $html = '<ol class="st-track' . ($compact ? ' compact' : '') . ($timeline['cancelled'] ? ' is-cancelled' : '') . '">';
    foreach ($timeline['steps'] as $step) {
        $html .= '<li class="st-track-step ' . $step['state'] . '"' . ($step['state'] === 'current' ? ' aria-current="step"' : '') . '>'
            . '<span class="st-track-dot"><i class="fas ' . ($step['state'] === 'done' ? 'fa-check' : $step['icon']) . '" aria-hidden="true"></i></span>'
            . '<span class="st-track-text"><strong>' . htmlspecialchars($step['label'], ENT_QUOTES, 'UTF-8') . '</strong>';
        if (!empty($step['time'])) {
            $html .= '<small>' . date('j M Y, g:i A', strtotime($step['time'])) . '</small>';
        } elseif ($step['state'] === 'current') {
            $html .= '<small>In progress</small>';
        } elseif ($step['state'] === 'todo') {
            $html .= '<small>Not yet</small>';
        }
        $html .= '</span></li>';
    }
    return $html . '</ol>';
}
