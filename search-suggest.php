<?php
/**
 * Live search suggestions for the search boxes (js/search-suggest.js).
 * GET search-suggest.php?q=hedph  →  JSON with up to 6 products, matching categories and stores,
 * and a "did you mean" spelling fix. Plain PHP + MySQL (includes/smart.php), read-only, so it runs
 * on free hosting. Only products that are for sale are returned.
 */
session_start();
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/python-client.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, max-age=60');
header('X-Content-Type-Options: nosniff');

$q = isset($_GET['q']) && is_string($_GET['q']) ? trim(mb_substr($_GET['q'], 0, 60)) : '';
if (mb_strlen($q) < 2) {
    echo json_encode(['q' => $q, 'products' => [], 'categories' => [], 'stores' => [], 'did_you_mean' => null]);
    exit();
}

$catalog = [];
try {
    $catalog = smart_catalog($pdo);
} catch (Throwable $e) {
    $catalog = [];
}

$qLower = mb_strtolower($q, 'UTF-8');
$byId = [];
foreach ($catalog as $p) {
    $byId[(int) $p['id']] = $p;
}

// 1) products: names that contain the text first (what people expect while typing), then the
//    similarity ranking for the rest and for typos
$picked = [];
foreach ($catalog as $p) {
    if (mb_stripos((string) $p['name'], $q, 0, 'UTF-8') !== false) {
        $picked[(int) $p['id']] = true;
    }
}
uksort($picked, function ($a, $b) use ($byId, $qLower) {
    $pa = mb_stripos($byId[$a]['name'], $qLower, 0, 'UTF-8');
    $pb = mb_stripos($byId[$b]['name'], $qLower, 0, 'UTF-8');
    return [$pa, (int) ($byId[$a]['stock_quantity'] <= 0)] <=> [$pb, (int) ($byId[$b]['stock_quantity'] <= 0)];
});
$didYouMean = null;
// short words (< 5 letters) only show real name matches (or a spelling fix): similarity guesses
// on 3-4 letters are too loose ("glow" would match "Willow")
if (!$picked && mb_strlen($q) < 5) {
    $didYouMean = smart_did_you_mean($catalog, $q);
    if ($didYouMean !== null) {
        foreach ($catalog as $p) {
            if (mb_stripos((string) $p['name'], $didYouMean, 0, 'UTF-8') !== false) {
                $picked[(int) $p['id']] = true;
            }
        }
    }
} elseif (count($picked) < 6 && mb_strlen($q) >= 5) {
    $ranked = smart_keep_close(smart_search_rank($catalog, $q, 12, 0.12));
    if (!$ranked && !$picked) {
        $didYouMean = smart_did_you_mean($catalog, $q);
        if ($didYouMean !== null) {
            $ranked = smart_keep_close(smart_search_rank($catalog, $didYouMean, 12, 0.12));
        }
    }
    foreach ($ranked as $r) {
        $picked[(int) $r['id']] = true;
    }
}

$products = [];
foreach (array_slice(array_keys($picked), 0, 6) as $pid) {
    $p = $byId[$pid];
    $img = store_image($p['image'] ?? null, true);
    $products[] = [
        'id' => $pid,
        'name' => (string) $p['name'],
        'price' => store_money($p['price']),
        'image' => $img,
        'category' => (string) ($p['category_name'] ?? ''),
        'store' => (string) ($p['store_name'] ?? ''),
        'in_stock' => (int) $p['stock_quantity'] > 0,
        'url' => 'product.php?id=' . $pid,
    ];
}

// 2) categories and stores whose name contains the text
$categories = [];
$stores = [];
foreach ($catalog as $p) {
    $cn = (string) ($p['category_name'] ?? '');
    if ($cn !== '' && mb_stripos($cn, $q, 0, 'UTF-8') !== false) {
        $categories[(int) $p['category_id']] = ['id' => (int) $p['category_id'], 'name' => $cn,
            'url' => 'product-list.php?category=' . (int) $p['category_id']];
    }
    $sn = (string) ($p['store_name'] ?? '');
    if ($sn !== '' && mb_stripos($sn, $q, 0, 'UTF-8') !== false) {
        $stores[(int) $p['supplier_id']] = ['id' => (int) $p['supplier_id'], 'name' => $sn,
            'url' => 'product-list.php?supplier=' . (int) $p['supplier_id']];
    }
}

echo json_encode([
    'q' => $q,
    'products' => $products,
    'categories' => array_slice(array_values($categories), 0, 3),
    'stores' => array_slice(array_values($stores), 0, 3),
    'did_you_mean' => $didYouMean,
    'all_url' => 'product-list.php?' . http_build_query(['search' => $didYouMean ?? $q]),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
