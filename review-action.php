<?php
/**
 * Save or delete the buyer's review of a product.
 *
 * POST fields: product_id, action (save | delete), rating (1-5), title, body, csrf_token.
 * Only buyers who received the product (a delivered order containing it) can write a review.
 * One review per buyer per product: saving again replaces the old one.
 */
session_start();
require_once 'config/database.php';
require_once 'includes/csrf.php';
require_once 'includes/reviews.php';

$product_id = isset($_POST['product_id']) && is_scalar($_POST['product_id']) ? (int) $_POST['product_id'] : 0;

/** Back to the product's review section with a message. */
function review_back($product_id, $ok, $message)
{
    $target = $product_id > 0
        // rv=1: product.php shows the message inside the reviews section (where the page scrolls to)
        ? 'product.php?' . http_build_query(['id' => $product_id, 'rv' => 1, ($ok ? 'success' : 'error') => $message]) . '#reviews'
        : 'product-list.php';
    header('Location: ' . $target);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . ($product_id > 0 ? 'product.php?id=' . $product_id : 'product-list.php'));
    exit();
}
if (!isset($_SESSION['user_id'])) {
    header('Location: login.php?' . http_build_query([
        'redirect' => $product_id > 0 ? 'product.php?id=' . $product_id : 'index.php',
        'notice' => 'Sign in to write a review.',
    ]));
    exit();
}
if (($_SESSION['role'] ?? '') !== 'buyer') {
    review_back($product_id, false, 'Only buyers can write reviews.');
}
if (!csrf_valid()) {
    review_back($product_id, false, 'Your session expired. Please try again.');
}
if ($product_id <= 0) {
    review_back(0, false, 'Product not found.');
}

$user_id = (int) $_SESSION['user_id'];
$action = ($_POST['action'] ?? 'save') === 'delete' ? 'delete' : 'save';

try {
    if ($action === 'delete') {
        $stmt = $pdo->prepare('DELETE FROM product_reviews WHERE user_id = ? AND product_id = ?');
        $stmt->execute([$user_id, $product_id]);
        review_back($product_id, true, $stmt->rowCount() > 0 ? 'Your review was deleted.' : 'There was no review to delete.');
    }

    if (!review_can_write($pdo, $user_id, $product_id)) {
        review_back($product_id, false, 'You can review this product once an order containing it has been delivered to you.');
    }

    $rating = isset($_POST['rating']) && is_scalar($_POST['rating']) ? (int) $_POST['rating'] : 0;
    $title = trim(is_string($_POST['title'] ?? null) ? $_POST['title'] : '');
    $body = trim(is_string($_POST['body'] ?? null) ? $_POST['body'] : '');
    // Collapse runs of blank lines and limit the length
    $title = mb_substr(preg_replace('/\s+/u', ' ', $title), 0, 120);
    $body = mb_substr(preg_replace("/\n{3,}/", "\n\n", str_replace("\r\n", "\n", $body)), 0, 2000);

    if ($rating < 1 || $rating > 5) {
        review_back($product_id, false, 'Please choose a star rating from 1 to 5.');
    }

    $own = review_own($pdo, $user_id, $product_id);
    if ($own) {
        $pdo->prepare('UPDATE product_reviews SET rating = ?, title = ?, body = ?, updated_at = NOW() WHERE id = ?')
            ->execute([$rating, $title, $body !== '' ? $body : null, $own['id']]);
        review_back($product_id, true, 'Your review was updated. Thank you!');
    }
    $pdo->prepare('INSERT INTO product_reviews (product_id, user_id, rating, title, body) VALUES (?, ?, ?, ?, ?)')
        ->execute([$product_id, $user_id, $rating, $title, $body !== '' ? $body : null]);
    review_back($product_id, true, 'Thank you! Your review is now on the product page.');
} catch (PDOException $e) {
    error_log('review-action: ' . $e->getMessage());
    review_back($product_id, false, 'We could not save your review. Please try again.');
}
