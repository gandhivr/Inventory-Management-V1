<?php
// Old address for deleting an order.
// Deleting used to happen straight from this link (a GET request), so any page could
// trigger it for a signed-in admin. Now it only forwards to the confirmation page,
// where the admin has to press "Delete Order" (a POST with a CSRF token).
session_start();

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: login.php');
    exit();
}

$order_id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
header('Location: ' . ($order_id > 0 ? 'delete-order.php?id=' . $order_id : 'admin-orders.php'));
exit();
