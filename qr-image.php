<?php
/**
 * QR Code PNG for a product or order link, generated in pure PHP (includes/qr.php + GD).
 * Supports public product links (?type=product&id=...) and authorized order links (?type=order&id=...).
 */
session_start();
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/qr.php';

$type = $_GET['type'] ?? '';
$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;

if ($id <= 0 || !in_array($type, ['product', 'order'], true)) {
    http_response_code(400);
    exit();
}

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$baseDir = rtrim(str_replace('\\', '/', dirname($_SERVER['PHP_SELF'] ?? '/')), '/');
$baseUrl = $scheme . '://' . $host . ($baseDir ? $baseDir : '');

if ($type === 'product') {
    $stmt = $pdo->prepare("SELECT id FROM products WHERE id = ? AND COALESCE(is_deleted, 0) = 0");
    $stmt->execute([$id]);
    if (!$stmt->fetchColumn()) {
        http_response_code(404);
        exit();
    }
    $targetUrl = $baseUrl . '/product.php?id=' . $id;
} else {
    if (!isset($_SESSION['user_id'])) {
        http_response_code(403);
        exit();
    }
    $uid = (int) $_SESSION['user_id'];
    $role = $_SESSION['role'] ?? '';
    if ($role === 'admin') {
        $stmt = $pdo->prepare('SELECT id FROM orders WHERE id = ?');
        $stmt->execute([$id]);
    } elseif ($role === 'buyer') {
        $stmt = $pdo->prepare('SELECT id FROM orders WHERE id = ? AND user_id = ?');
        $stmt->execute([$id, $uid]);
    } elseif ($role === 'supplier') {
        $stmt = $pdo->prepare('SELECT o.id FROM orders o JOIN order_items oi ON oi.order_id = o.id JOIN products p ON p.id = oi.product_id WHERE o.id = ? AND p.supplier_id = ? LIMIT 1');
        $stmt->execute([$id, $uid]);
    } else {
        http_response_code(403);
        exit();
    }
    if (!$stmt->fetchColumn()) {
        http_response_code(404);
        exit();
    }
    $targetUrl = $baseUrl . '/order-details.php?id=' . $id;
}

// Same look as the old Python version: 8px per module, 2-module quiet zone,
// error-correction level M, dark slate (#0f172a) on white.
try {
    $png = qr_png($targetUrl, 8, 2, 'M', '#0f172a');
} catch (Throwable $e) {
    error_log('qr-image.php: QR generation failed: ' . $e->getMessage());
    http_response_code(500);
    exit();
}

header('Content-Type: image/png');
header('Cache-Control: public, max-age=3600');
echo $png;
