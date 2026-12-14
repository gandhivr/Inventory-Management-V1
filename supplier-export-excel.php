<?php
/**
 * Styled multi-sheet Excel (.xlsx) export for Suppliers.
 * Built in pure PHP (includes/xlsx.php) so it works on free shared hosting:
 * no Python service, no Composer, no ZipArchive needed.
 *
 * Sheets:
 *   1. Inventory & Forecast - products + restock forecast, urgency colours, column chart
 *   2. Store Orders         - orders containing this store's products, with total revenue
 *   3. Summary              - headline numbers for the store
 */
session_start();
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/address-helpers.php';
require_once __DIR__ . '/includes/python-client.php';
require_once __DIR__ . '/includes/xlsx.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'supplier') {
    header('Location: login.php');
    exit();
}

ensureOrderShippingColumns($pdo);
$supplierId = (int) $_SESSION['user_id'];
$profile = getSupplierProfile($pdo, $supplierId);
$storeName = $profile['company_name'] ?: ($_SESSION['username'] ?? 'ProStock Store');

$pStmt = $pdo->prepare('SELECT id, name, price, stock_quantity FROM products WHERE supplier_id = ? AND COALESCE(is_deleted, 0) = 0 ORDER BY id DESC');
$pStmt->execute([$supplierId]);
$products = $pStmt->fetchAll(PDO::FETCH_ASSOC);

$oStmt = $pdo->prepare("
    SELECT o.id, o.status, o.created_at, u.username AS buyer_name,
           COALESCE(NULLIF(o.shipping_name, ''), NULLIF(u.name, ''), u.username) AS recipient,
           COALESCE(NULLIF(o.shipping_address, ''), bp.address, '') AS delivery_address,
           COALESCE(NULLIF(o.shipping_phone, ''), bp.phone, '') AS recipient_phone,
           SUM(oi.quantity * oi.price) AS store_subtotal
    FROM orders o
    JOIN order_items oi ON oi.order_id = o.id
    JOIN products p ON p.id = oi.product_id
    JOIN users u ON u.id = o.user_id
    LEFT JOIN buyer_profile bp ON bp.user_id = u.id
    WHERE p.supplier_id = ?
    GROUP BY o.id
    ORDER BY o.created_at DESC
");
$oStmt->execute([$supplierId]);
$orders = $oStmt->fetchAll(PDO::FETCH_ASSOC);

$forecast = py_supplier_forecast($pdo, $supplierId);

try {
    $xlsx = buildSupplierWorkbook((string) $storeName, $products, $orders, $forecast);
} catch (Throwable $e) {
    error_log('Excel export failed: ' . $e->getMessage());
    // Graceful fallback: plain CSV export still works
    header('Location: supplier-export-products-csv.php');
    exit();
}

$safeName = trim((string) preg_replace('/[^a-z0-9_-]+/i', '-', strtolower((string) $storeName)), '-');
if ($safeName === '') {
    $safeName = 'store';
}
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="' . $safeName . '-report.xlsx"');
header('Content-Length: ' . strlen($xlsx));
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
echo $xlsx;
exit();

/**
 * Build the workbook bytes. Kept as a function so it can be tested without a web request.
 */
function buildSupplierWorkbook(string $storeName, array $products, array $orders, array $forecast): string
{
    $x = new ProStockXlsx($storeName . ' Report', 'ProStock');

    // Styles (same palette as the earlier XlsxWriter version)
    $x->addStyle('title', ['bold' => true, 'size' => 15, 'color' => '0F172A']);
    $x->addStyle('sub', ['size' => 10, 'color' => '64748B']);
    $x->addStyle('hdr', ['bold' => true, 'fill' => '1E3A8A', 'color' => 'FFFFFF', 'border' => true, 'align' => 'left']);
    $x->addStyle('cell', ['border' => true, 'valign' => 'top']);
    $x->addStyle('wrap', ['border' => true, 'valign' => 'top', 'wrap' => true]);
    $x->addStyle('int', ['border' => true, 'numFmt' => '#,##0', 'valign' => 'top']);
    $x->addStyle('dec', ['border' => true, 'numFmt' => '0.00', 'valign' => 'top']);
    $x->addStyle('curr', ['border' => true, 'numFmt' => '"₹"#,##0.00', 'valign' => 'top']);
    $x->addStyle('date', ['border' => true, 'numFmt' => 'yyyy-mm-dd hh:mm', 'align' => 'left', 'valign' => 'top']);
    $x->addStyle('crit', ['bold' => true, 'fill' => 'FEE2E2', 'color' => '991B1B', 'border' => true]);
    $x->addStyle('warn', ['bold' => true, 'fill' => 'FEF3C7', 'color' => '92400E', 'border' => true]);
    $x->addStyle('ok', ['bold' => true, 'fill' => 'D1FAE5', 'color' => '065F46', 'border' => true]);
    $x->addStyle('slow', ['bold' => true, 'fill' => 'E2E8F0', 'color' => '334155', 'border' => true]);
    $x->addStyle('total_curr', ['bold' => true, 'border' => true, 'numFmt' => '"₹"#,##0.00']);
    $x->addStyle('label', ['bold' => true, 'border' => true]);

    $generated = date('Y-m-d H:i');
    $engine = (($forecast['powered_by'] ?? 'php') === 'python') ? 'Python forecast service' : 'built-in PHP forecast';

    // ---------- Sheet 1: Inventory & Forecast ----------
    $inv = $x->addSheet('Inventory & Forecast');
    $x->writeCell($inv, 0, 0, $storeName . ' — Inventory & Restock Forecast', 'title');
    $x->writeCell($inv, 1, 0, 'Generated ' . $generated . ' · forecast by ' . $engine, 'sub');

    $invHeaders = ['Product ID', 'Product Name', 'Price', 'Current Stock', 'Sold (30d)', 'Daily Velocity', 'Days Left', 'Suggested Reorder', 'Urgency', 'Trend'];
    $x->writeRow($inv, 3, $invHeaders, 'hdr');

    $fcMap = [];
    foreach (($forecast['items'] ?? []) as $f) {
        if (isset($f['id'])) {
            $fcMap[(int) $f['id']] = $f;
        }
    }

    $row = 4;
    foreach ($products as $p) {
        $pid = (int) $p['id'];
        $stock = (int) ($p['stock_quantity'] ?? 0);
        $fc = $fcMap[$pid] ?? [];
        $urgency = (string) (($fc['urgency'] ?? '') !== '' ? $fc['urgency'] : ($stock === 0 ? 'Critical' : 'Healthy'));
        $uStyle = match ($urgency) {
            'Critical' => 'crit',
            'Reorder Soon' => 'warn',
            'Slow Moving' => 'slow',
            default => 'ok',
        };
        $daysLeft = $fc['days_until_stockout'] ?? null;

        $x->writeRow($inv, $row, [
            [$pid, 'int'],
            [(string) ($p['name'] ?? ''), 'cell'],
            [(float) ($p['price'] ?? 0), 'curr'],
            [$stock, 'int'],
            [(int) ($fc['sold_30d'] ?? 0), 'int'],
            [(float) ($fc['daily_velocity'] ?? 0), 'dec'],
            is_numeric($daysLeft) ? [(float) $daysLeft, 'dec'] : ['N/A', 'cell'],
            [(int) ($fc['recommended_reorder'] ?? 0), 'int'],
            [$urgency, $uStyle],
            [(string) (($fc['trend'] ?? '') !== '' ? $fc['trend'] : 'Steady'), 'cell'],
        ]);
        $row++;
    }
    $lastInvRow = max(3, $row - 1);

    $x->setColumnWidth($inv, 0, 0, 11);
    $x->setColumnWidth($inv, 1, 1, 34);
    $x->setColumnWidth($inv, 2, 9, 16);
    $x->freezePanes($inv, 4);
    $x->autoFilter($inv, 3, 0, $lastInvRow, 9);

    if ($products) {
        // Column chart of the first 10 products: current stock vs suggested reorder
        $x->addColumnChart($inv, [
            'title' => 'Stock vs Suggested Reorder',
            'categories' => [4, min(3 + count($products), 13), 1],
            'series' => [
                ['name' => 'Current Stock', 'col' => 3, 'color' => '2563EB'],
                ['name' => 'Suggested Reorder', 'col' => 7, 'color' => '059669'],
            ],
            'anchor' => [count($products) + 6, 1],
            'width' => 640,
            'height' => 320,
        ]);
    }

    // ---------- Sheet 2: Store Orders ----------
    $ord = $x->addSheet('Store Orders');
    $x->writeCell($ord, 0, 0, $storeName . ' — Store Orders & Delivery Destinations', 'title');
    $x->writeCell($ord, 1, 0, 'Generated ' . $generated . ' · Store Share = this store\'s items in each order', 'sub');
    $x->writeRow($ord, 3, ['Order ID', 'Buyer', 'Delivery Address', 'Phone', 'Status', 'Order Date', 'Store Share'], 'hdr');

    $row = 4;
    $revenue = 0.0;
    $statusCounts = [];
    foreach ($orders as $o) {
        $share = (float) ($o['store_subtotal'] ?? 0);
        $status = (string) ($o['status'] ?? '');
        $statusCounts[$status] = ($statusCounts[$status] ?? 0) + 1;
        if (strtolower($status) !== 'cancelled') {
            $revenue += $share;
        }
        $created = (string) ($o['created_at'] ?? '');
        $dt = $created !== '' ? DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $created) : false;

        $x->writeRow($ord, $row, [
            [(int) $o['id'], 'int'],
            [(string) (($o['recipient'] ?? '') !== '' ? $o['recipient'] : ($o['buyer_name'] ?? '')), 'cell'],
            [(string) ($o['delivery_address'] ?? ''), 'wrap'],
            [(string) ($o['recipient_phone'] ?? ''), 'cell'],
            [$status !== '' ? ucfirst($status) : '', 'cell'],
            $dt ? [$dt, 'date'] : [$created, 'cell'],
            [$share, 'curr'],
        ]);
        $row++;
    }
    $lastOrdRow = max(3, $row - 1);

    $allTotal = 0.0;
    foreach ($orders as $o) {
        $allTotal += (float) ($o['store_subtotal'] ?? 0);
    }
    if ($orders) {
        // Written as a value, not a formula (the workbook never contains formulas).
        $x->writeCell($ord, $row, 5, 'Total (all orders)', 'hdr');
        $x->writeCell($ord, $row, 6, round($allTotal, 2), 'total_curr');
    }

    $x->setColumnWidth($ord, 0, 0, 11);
    $x->setColumnWidth($ord, 1, 1, 22);
    $x->setColumnWidth($ord, 2, 2, 38);
    $x->setColumnWidth($ord, 3, 6, 18);
    $x->freezePanes($ord, 4);
    $x->autoFilter($ord, 3, 0, $lastOrdRow, 6);

    // ---------- Sheet 3: Summary ----------
    $sum = $x->addSheet('Summary');
    $x->writeCell($sum, 0, 0, $storeName . ' — Store Summary', 'title');
    $x->writeCell($sum, 1, 0, 'Generated ' . $generated, 'sub');
    $x->writeRow($sum, 3, ['Metric', 'Value'], 'hdr');

    $units = 0;
    $stockValue = 0.0;
    foreach ($products as $p) {
        $units += (int) ($p['stock_quantity'] ?? 0);
        $stockValue += (int) ($p['stock_quantity'] ?? 0) * (float) ($p['price'] ?? 0);
    }
    $fs = $forecast['summary'] ?? [];

    $metrics = [
        ['Active products', count($products), 'int'],
        ['Units in stock', $units, 'int'],
        ['Stock value (at selling price)', round($stockValue, 2), 'curr'],
        ['Orders with this store\'s items', count($orders), 'int'],
        ['Store revenue (excluding cancelled)', round($revenue, 2), 'curr'],
        ['Critical products', (int) ($fs['critical_count'] ?? 0), 'int'],
        ['Reorder-soon products', (int) ($fs['reorder_count'] ?? 0), 'int'],
        ['Suggested reorder units', (int) ($fs['total_recommended_units'] ?? 0), 'int'],
        ['Estimated restock value', (float) ($fs['estimated_restock_value'] ?? 0), 'curr'],
        ['Forecast engine', $engine, 'cell'],
    ];
    $row = 4;
    foreach ($metrics as [$label, $value, $style]) {
        $x->writeRow($sum, $row++, [[$label, 'label'], [$value, $style]]);
    }

    if ($statusCounts) {
        $row++;
        $x->writeRow($sum, $row++, ['Order status', 'Orders'], 'hdr');
        ksort($statusCounts);
        foreach ($statusCounts as $status => $n) {
            $x->writeRow($sum, $row++, [[$status !== '' ? ucfirst((string) $status) : '(none)', 'label'], [$n, 'int']]);
        }
    }

    $x->setColumnWidth($sum, 0, 0, 36);
    $x->setColumnWidth($sum, 1, 1, 26);

    return $x->output();
}
