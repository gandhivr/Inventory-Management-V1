<?php
/**
 * "Recently viewed" products, kept in a cookie (ps_recent = "17,23,5", newest first, max 12).
 * Works for guests and buyers without any database table, so it costs nothing on free hosting.
 * The cookie only holds product ids; products are loaded again (and filtered to what is for sale)
 * every time they are shown.
 */

const RECENT_COOKIE = 'ps_recent';
const RECENT_MAX = 12;

/** Product ids from the cookie, newest first (only positive integers, no duplicates). */
function recent_ids(): array
{
    $raw = $_COOKIE[RECENT_COOKIE] ?? '';
    if (!is_string($raw) || $raw === '') {
        return [];
    }
    $ids = [];
    foreach (explode(',', substr($raw, 0, 200)) as $part) {
        $n = (int) $part;
        if ($n > 0 && !in_array($n, $ids, true)) {
            $ids[] = $n;
        }
    }
    return array_slice($ids, 0, RECENT_MAX);
}

/** Put a product at the front of the list. Call before any HTML is sent. */
function recent_track(int $productId): void
{
    if ($productId <= 0 || headers_sent()) {
        return;
    }
    $ids = array_values(array_diff(recent_ids(), [$productId]));
    array_unshift($ids, $productId);
    $ids = array_slice($ids, 0, RECENT_MAX);
    $value = implode(',', $ids);
    setcookie(RECENT_COOKIE, $value, [
        'expires' => time() + 30 * 86400,
        'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    $_COOKIE[RECENT_COOKIE] = $value;
}

/** The recently viewed products that are still for sale, newest first. */
function recent_products(PDO $pdo, array $exclude = [], int $limit = 8): array
{
    $ids = array_values(array_diff(recent_ids(), array_map('intval', $exclude)));
    if (!$ids) {
        return [];
    }
    $list = implode(',', array_map('intval', $ids)); // integers only
    try {
        $rows = $pdo->query(store_product_sql() . ' WHERE ' . STORE_VISIBLE_SQL . " AND p.id IN ($list) ORDER BY FIELD(p.id, $list)")
            ->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return [];
    }
    return array_slice($rows, 0, $limit);
}
