<?php
/**
 * Product reviews
 * ---------------
 * 1-5 stars with an optional title and text. One review per buyer per product (writing again
 * replaces it). Only buyers who received the product (an order for it with status 'completed',
 * shown to buyers as "Delivered") can review it, so every review is a verified purchase.
 */

/** Average, count and how many reviews gave each number of stars. */
function review_summary(PDO $pdo, $product_id)
{
    $summary = ['avg' => 0.0, 'count' => 0, 'dist' => [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0]];
    try {
        $stmt = $pdo->prepare('SELECT rating, COUNT(*) AS n FROM product_reviews WHERE product_id = ? GROUP BY rating');
        $stmt->execute([(int) $product_id]);
        $sum = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $r = (int) $row['rating'];
            if (isset($summary['dist'][$r])) {
                $summary['dist'][$r] = (int) $row['n'];
                $summary['count'] += (int) $row['n'];
                $sum += $r * (int) $row['n'];
            }
        }
        if ($summary['count'] > 0) {
            $summary['avg'] = round($sum / $summary['count'], 1);
        }
    } catch (PDOException $e) {
        // reviews table missing (migration not run): show no reviews
    }
    return $summary;
}

/** Reviews for a product, newest first. */
function review_list(PDO $pdo, $product_id, $limit = 10)
{
    try {
        $sql = 'SELECT r.id, r.user_id, r.rating, r.title, r.body, r.created_at, r.updated_at, u.name, u.username
                FROM product_reviews r JOIN users u ON u.id = r.user_id
                WHERE r.product_id = ?
                ORDER BY COALESCE(r.updated_at, r.created_at) DESC, r.id DESC';
        if ($limit !== null) {
            $sql .= ' LIMIT ' . max(1, (int) $limit);
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute([(int) $product_id]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return [];
    }
}

/** True when this buyer has a delivered order containing the product. */
function review_can_write(PDO $pdo, $user_id, $product_id)
{
    try {
        $stmt = $pdo->prepare("SELECT 1 FROM orders o JOIN order_items oi ON oi.order_id = o.id
                               WHERE o.user_id = ? AND oi.product_id = ? AND o.status = 'completed' LIMIT 1");
        $stmt->execute([(int) $user_id, (int) $product_id]);
        return (bool) $stmt->fetchColumn();
    } catch (PDOException $e) {
        return false;
    }
}

/** The buyer's own review of a product, or null. */
function review_own(PDO $pdo, $user_id, $product_id)
{
    try {
        $stmt = $pdo->prepare('SELECT id, rating, title, body, created_at, updated_at FROM product_reviews WHERE user_id = ? AND product_id = ?');
        $stmt->execute([(int) $user_id, (int) $product_id]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (PDOException $e) {
        return null;
    }
}

/**
 * Name shown on a review: first name + first letter of the last name ("Vraj G."),
 * or the username when no full name is saved. Keeps full names private.
 */
function review_display_name($name, $username)
{
    $parts = preg_split('/\s+/', trim((string) $name), -1, PREG_SPLIT_NO_EMPTY);
    if (!$parts) {
        return (string) $username;
    }
    $shown = $parts[0];
    if (count($parts) > 1) {
        $shown .= ' ' . mb_strtoupper(mb_substr(end($parts), 0, 1)) . '.';
    }
    return $shown;
}
