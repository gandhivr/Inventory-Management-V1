<?php
/**
 * Change an order's status (admin or seller).
 *
 * - Admins may set any status.
 * - A seller may only change orders that contain their products, and only one step forward:
 *   pending -> processing (or cancelled), processing -> shipped (or cancelled), shipped -> completed.
 *   A seller can't cancel an order that also has other sellers' items (only the admin can).
 * - Every form must send the CSRF token, so another website can't change orders.
 * - Stock and the tracking history are kept right by order_change_status() in includes/orders.php.
 *
 * Answers with JSON for AJAX callers, otherwise redirects back (to the page named in "return"
 * when it is one of the seller / order pages, else to the order page) with a message.
 */
session_start();
require_once 'config/database.php';
require_once 'includes/csrf.php';
require_once 'includes/orders.php';
require_once 'includes/seller.php';
require_once 'includes/activity.php';

$wants_json = (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
    || (isset($_SERVER['HTTP_ACCEPT']) && stripos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false);

$order_id = isset($_POST['order_id']) && is_scalar($_POST['order_id']) ? (int) $_POST['order_id'] : 0;
$return_url = seller_safe_return($_POST['return'] ?? '');

// Send one answer (JSON or redirect) and stop the script
function send_order_status_response($success, $message, $http_code, $order_id, $wants_json, $return_url)
{
    if ($wants_json) {
        http_response_code($http_code);
        header('Content-Type: application/json');
        echo json_encode(['success' => $success, 'message' => $message]);
        exit();
    }
    $key = $success ? 'success' : 'error';
    if ($return_url !== null) {
        $target = store_url_with($return_url, $key, $message);
    } elseif ($order_id > 0) {
        $target = 'order-details.php?' . http_build_query(['id' => $order_id, $key => $message]);
    } elseif (($_SESSION['role'] ?? '') === 'supplier') {
        $target = 'supplier-orders.php?' . http_build_query([$key => $message]);
    } else {
        $target = 'admin-orders.php';
    }
    header('Location: ' . $target);
    exit();
}

if (!isset($_SESSION['user_id'])) {
    if (!$wants_json) {
        header('Location: login.php');
        exit();
    }
    send_order_status_response(false, 'Unauthorized', 403, $order_id, $wants_json, $return_url);
}

// Only admins and sellers may change an order status (buyers cancel with cancel-order.php)
$role = $_SESSION['role'] ?? '';
if (!in_array($role, ['admin', 'supplier'], true)) {
    send_order_status_response(false, 'Unauthorized', 403, $order_id, $wants_json, $return_url);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    send_order_status_response(false, 'Invalid request method', 405, $order_id, $wants_json, $return_url);
}

if (!csrf_valid()) {
    send_order_status_response(false, 'Your session expired. Please reload the page and try again.', 403, $order_id, $wants_json, $return_url);
}

$status = isset($_POST['status']) && is_string($_POST['status']) ? $_POST['status'] : '';
if ($order_id <= 0) {
    send_order_status_response(false, 'Invalid order', 400, $order_id, $wants_json, $return_url);
}
if (!in_array($status, order_statuses(), true)) {
    send_order_status_response(false, 'Invalid status', 400, $order_id, $wants_json, $return_url);
}

$user_id = (int) $_SESSION['user_id'];

try {
    // Lock the order while checking the rules, so two clicks (or two sellers) can't race each other
    $pdo->beginTransaction();
    $stmt = $pdo->prepare('SELECT id, status FROM orders WHERE id = ? FOR UPDATE');
    $stmt->execute([$order_id]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$order) {
        $pdo->rollBack();
        send_order_status_response(false, 'Order not found', 404, $order_id, $wants_json, $return_url);
    }

    if ($role === 'supplier') {
        $stmt = $pdo->prepare('SELECT EXISTS (SELECT 1 FROM order_items oi JOIN products p ON oi.product_id = p.id
                                              WHERE oi.order_id = ? AND p.supplier_id = ?)');
        $stmt->execute([$order_id, $user_id]);
        if (!(int) $stmt->fetchColumn()) {
            $pdo->rollBack();
            send_order_status_response(false, 'You can only update orders that contain your products', 403, $order_id, $wants_json, $return_url);
        }

        $old = seller_status($order['status']);
        if ($old === $status) {
            $pdo->rollBack();
            send_order_status_response(true, 'The order was already ' . order_status_info($status)['badge'] . '.', 200, $order_id, $wants_json, $return_url);
        }
        if (!seller_can_set($old, $status)) {
            $pdo->rollBack();
            $from = order_status_info($old)['badge'];
            $to = order_status_info($status)['badge'];
            send_order_status_response(false, "This order is $from, so it can't be changed to $to. Ask the admin if something went wrong.", 409, $order_id, $wants_json, $return_url);
        }
        if ($status === 'cancelled' && seller_other_items($pdo, $order_id, $user_id) > 0) {
            $pdo->rollBack();
            send_order_status_response(false, 'This order also has items from other sellers, so only the admin can cancel it.', 409, $order_id, $wants_json, $return_url);
        }
    }

    $note = $role === 'admin' ? 'Updated by admin' : 'Updated by seller';
    [$ok, $message] = order_change_status($pdo, $order_id, $status, $user_id, $note);
    if ($ok) {
        activity_log($pdo, 'order.status', 'order', $order_id,
            order_status_info(seller_status($order['status']))['badge'] . ' → ' . order_status_info($status)['badge']);
        $pdo->commit();
        if ((string) $order['status'] !== $status) {
            // Tell the buyer (Processing / Shipped / Delivered / Cancelled); sent after the response is done
            require_once 'includes/mailer.php';
            mailer_send_order_status($pdo, $order_id, $status, $role);
        }
    } else {
        $pdo->rollBack();
    }
    send_order_status_response($ok, $message, $ok ? 200 : 409, $order_id, $wants_json, $return_url);
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('update-order-status: ' . $e->getMessage());
    send_order_status_response(false, 'Database error', 500, $order_id, $wants_json, $return_url);
}
