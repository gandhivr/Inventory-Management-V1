<?php
/**
 * Smart features (search ranking, "frequently bought together", seller restock forecast).
 *
 * The work is done in plain PHP by includes/smart.php, so it runs on free shared hosting.
 * The optional Python microservice (python_service/, start-python-service.bat) runs the same
 * algorithms; it is only called when python_service_enabled() says so (set up on purpose, or this
 * PC), with a short timeout, and after one failure it is skipped for the rest of the request.
 * Results have the same shape either way; 'powered_by' says which engine answered.
 */
require_once __DIR__ . '/../config/python-service.php';
require_once __DIR__ . '/store.php';
require_once __DIR__ . '/smart.php';

/** True until a call to the Python service fails during this request. */
function py_available(): bool
{
    return empty($GLOBALS['__py_down']) && python_service_enabled() && function_exists('curl_init');
}

function py_request(string $endpoint, ?array $payload, int $timeout, bool $json)
{
    if (!py_available()) {
        return null;
    }
    $ch = curl_init(python_service_url() . $endpoint);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT_MS => 400,   // a stopped service must not slow the page down
        CURLOPT_TIMEOUT => $timeout,
    ];
    if ($payload !== null) {
        $opts[CURLOPT_POST] = true;
        $opts[CURLOPT_HTTPHEADER] = ['Content-Type: application/json', 'Accept: application/json'];
        $opts[CURLOPT_POSTFIELDS] = json_encode($payload);
    }
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($code < 200 || $code >= 300 || !$raw) {
        $GLOBALS['__py_down'] = true;
        return null;
    }
    if (!$json) {
        return $raw;
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : null;
}

function py_post_json(string $endpoint, array $payload, int $timeout = 2): ?array
{
    return py_request($endpoint, $payload, $timeout, true);
}

function py_post_binary(string $endpoint, array $payload, int $timeout = 8): ?string
{
    return py_request($endpoint, $payload, $timeout, false);
}

function py_get_binary(string $endpoint, int $timeout = 2): ?string
{
    return py_request($endpoint, null, $timeout, false);
}

/** Products for sale, as used by search and recommendations (cached for the request). */
function smart_catalog(PDO $pdo, bool $inStockOnly = false): array
{
    $key = $inStockOnly ? 'in' : 'all';
    if (!isset($GLOBALS['__smart_catalog'][$key])) {
        $sql = store_product_sql() . ' WHERE ' . STORE_VISIBLE_SQL . ($inStockOnly ? ' AND p.stock_quantity > 0' : '') . ' LIMIT 400';
        $GLOBALS['__smart_catalog'][$key] = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }
    return $GLOBALS['__smart_catalog'][$key];
}

/**
 * Typo-tolerant ranked product search (TF-IDF + character 3-grams).
 * Returns full product rows, best match first ([] when nothing matches).
 */
function py_semantic_search(PDO $pdo, string $query, int $limit = 4): array
{
    try {
        $all = smart_catalog($pdo);
        if (!$all || trim($query) === '') {
            return [];
        }
        $ranked = null;
        if (py_available()) {
            $compact = array_map(fn($p) => [
                'id' => (int) $p['id'],
                'name' => (string) $p['name'],
                'description' => mb_substr((string) ($p['description'] ?? ''), 0, 400),
                'category' => (string) ($p['category_name'] ?? ''),
                'store_name' => (string) ($p['store_name'] ?? ''),
                'stock_quantity' => (int) ($p['stock_quantity'] ?? 0),
            ], $all);
            $res = py_post_json('/api/search-rank', ['query' => $query, 'products' => $compact, 'limit' => $limit], 2);
            if ($res && isset($res['results'])) {
                $ranked = $res['results'];
            }
        }
        if ($ranked === null) {
            $ranked = smart_search_rank($all, $query, $limit);
        }
        $byId = [];
        foreach ($all as $p) {
            $byId[(int) $p['id']] = $p;
        }
        $out = [];
        foreach ($ranked as $r) {
            $pid = (int) ($r['id'] ?? 0);
            if (isset($byId[$pid])) {
                $row = $byId[$pid];
                $row['_score'] = (float) ($r['score'] ?? 0);
                $out[] = $row;
            }
        }
        return $out;
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * "Frequently bought together" for the given products: co-purchases in past orders first,
 * then same-category and well-rated products.
 */
function py_product_recommendations(PDO $pdo, array $targetIds, int $limit = 4): array
{
    $targetIds = array_values(array_unique(array_map('intval', $targetIds)));
    if (!$targetIds) {
        return ['powered_by' => 'php', 'items' => []];
    }

    try {
        $all = smart_catalog($pdo, true);
        if (!$all) {
            return ['powered_by' => 'php', 'items' => []];
        }

        // product ids of recent orders with 2+ different products (cancelled orders don't count)
        $basketRows = $pdo->query("
            SELECT oi.order_id, GROUP_CONCAT(DISTINCT oi.product_id) AS pids
            FROM order_items oi
            JOIN orders o ON o.id = oi.order_id
            WHERE COALESCE(o.status, 'pending') <> 'cancelled'
            GROUP BY oi.order_id
            HAVING COUNT(DISTINCT oi.product_id) >= 2
            ORDER BY oi.order_id DESC
            LIMIT 500
        ")->fetchAll(PDO::FETCH_ASSOC);
        $baskets = [];
        foreach ($basketRows as $b) {
            $baskets[] = array_map('intval', explode(',', (string) $b['pids']));
        }

        $engine = 'php';
        $recs = null;
        if (py_available()) {
            $compact = array_map(fn($p) => [
                'id' => (int) $p['id'],
                'category_id' => (int) ($p['category_id'] ?? 0),
                'stock_quantity' => (int) ($p['stock_quantity'] ?? 0),
                'avg_rating' => (float) ($p['avg_rating'] ?? 0),
            ], $all);
            $res = py_post_json('/api/recommend', [
                'target_ids' => $targetIds, 'products' => $compact, 'order_baskets' => $baskets, 'limit' => $limit,
            ], 2);
            if ($res && isset($res['recommendations'])) {
                $recs = $res['recommendations'];
                $engine = 'python';
            }
        }
        if ($recs === null) {
            $recs = smart_recommend($targetIds, $all, $baskets, $limit);
        }

        $byId = [];
        foreach ($all as $p) {
            $byId[(int) $p['id']] = $p;
        }
        $out = [];
        foreach ($recs as $r) {
            $pid = (int) ($r['id'] ?? 0);
            if (isset($byId[$pid])) {
                $row = $byId[$pid];
                $row['_rec_reason'] = $r['reason'] ?? 'Recommended';
                $row['_co_count'] = (int) ($r['co_count'] ?? 0);
                $out[] = $row;
            }
        }
        return ['powered_by' => $engine, 'items' => $out];
    } catch (Throwable $e) {
        return ['powered_by' => 'php', 'items' => []];
    }
}

/** Seller demand and restock forecast (sales per day, days of stock left, reorder amount, trend). */
function py_supplier_forecast(PDO $pdo, int $supplierId): array
{
    $empty = ['critical_count' => 0, 'reorder_count' => 0, 'total_recommended_units' => 0, 'estimated_restock_value' => 0.0];
    try {
        $pStmt = $pdo->prepare('SELECT id, name, price, stock_quantity FROM products WHERE supplier_id = ? AND COALESCE(is_deleted, 0) = 0 ORDER BY stock_quantity ASC, id DESC');
        $pStmt->execute([$supplierId]);
        $products = $pStmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$products) {
            return ['powered_by' => 'php', 'summary' => $empty, 'items' => []];
        }

        $sStmt = $pdo->prepare("
            SELECT oi.product_id, oi.quantity, o.created_at
            FROM order_items oi
            JOIN orders o ON o.id = oi.order_id
            JOIN products p ON p.id = oi.product_id
            WHERE p.supplier_id = ? AND COALESCE(o.status, 'pending') <> 'cancelled'
              AND o.created_at >= DATE_SUB(NOW(), INTERVAL 31 DAY)
        ");
        $sStmt->execute([$supplierId]);
        $sales = $sStmt->fetchAll(PDO::FETCH_ASSOC);

        if (py_available()) {
            $res = py_post_json('/api/supplier-forecast', ['products' => $products, 'sales' => $sales, 'horizon_days' => 21], 3);
            if ($res && !empty($res['ok'])) {
                return ['powered_by' => 'python', 'summary' => $res['summary'] ?? $empty, 'items' => $res['items'] ?? []];
            }
        }
        $fc = smart_forecast($products, $sales, 21);
        return ['powered_by' => 'php', 'summary' => $fc['summary'], 'items' => $fc['items']];
    } catch (Throwable $e) {
        return ['powered_by' => 'php', 'summary' => $empty, 'items' => []];
    }
}
