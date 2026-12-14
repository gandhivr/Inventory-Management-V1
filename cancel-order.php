<?php
/**
 * Buyer cancels one of their own orders.
 * Allowed only while the order is still "Pending" (the seller hasn't started on it).
 * The items go back into stock and the cancellation appears on the order's timeline.
 *
 * POST fields: order_id, return (buyer-orders | order-details), csrf_token
 */
session_start();
require_once 'config/database.php';
require_once 'includes/csrf.php';
require_once 'includes/orders.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'buyer') {
    header('Location: login.php');
    exit();
}

$order_id = isset($_POST['order_id']) && is_scalar($_POST['order_id']) ? (int) $_POST['order_id'] : 0;
$back_to_details = ($_POST['return'] ?? '') === 'order-details';

/** Back to the page the buyer came from, with a message. */
function cancel_back($order_id, $to_details, $ok, $message)
{
    $key = $ok ? 'success' : 'error';
    if ($to_details && $order_id > 0) {
        header('Location: order-details.php?' . http_build_query(['id' => $order_id, $key => $message]));
    } else {
        header('Location: buyer-orders.php?' . http_build_query([$key => $message]));
    }
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: buyer-orders.php');
    exit();
}
if (!csrf_valid()) {
    cancel_back($order_id, $back_to_details, false, 'Your session expired. Please try again.');
}
if ($order_id <= 0) {
    cancel_back(0, false, false, 'Order not found.');
}

[$ok, $message] = order_buyer_cancel($pdo, $order_id, (int) $_SESSION['user_id']);
if ($ok) {
    // Confirmation to the buyer + "don't ship" notice to each seller (mailer checks the order really is cancelled)
    require_once 'includes/mailer.php';
    mailer_send_buyer_cancelled($pdo, $order_id);
}
cancel_back($order_id, $back_to_details, $ok, $message);
