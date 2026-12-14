<?php
/**
 * Import / export products as CSV (seller)
 *
 * 1. Upload a CSV file (up to 500 products, 1 MB). Comma, semicolon or tab separated; Excel files saved
 *    as "CSV UTF-8" or plain "CSV" both work.
 * 2. Every row is checked and shown first: "Add" (no id) or "Update" (id of one of your products).
 *    If any row has a problem, nothing is imported and the problems are listed.
 * 3. Confirm: everything is saved in one go (all or nothing).
 *
 * ?template=1 downloads an empty template, ?export=1 downloads the seller's products in the same format,
 * so a seller can export, change prices or stock in Excel, and import the file again.
 */
require_once 'config/database.php';
require_once 'includes/seller.php';

$user_id = seller_require_login();
$role = 'supplier';

const SI_MAX_ROWS = 500;
const SI_MAX_BYTES = 1048576; // 1 MB
const SI_COLUMNS = ['id', 'name', 'description', 'price', 'stock', 'category'];

/** Spreadsheet-safe text: a cell starting with = + - @ would run as a formula in Excel, so it gets a ' in front. */
function si_cell($value)
{
    $value = (string) $value;
    if ($value !== '' && strpbrk($value[0], "=+-@\t\r") !== false) {
        return "'" . $value;
    }
    return $value;
}

/** Undo si_cell() when the same file comes back. */
function si_uncell($value)
{
    $value = trim((string) $value);
    if (strlen($value) > 1 && $value[0] === "'" && strpbrk($value[1], '=+-@') !== false) {
        return substr($value, 1);
    }
    return $value;
}

/** Send rows as a CSV download (UTF-8 with BOM so Excel shows ₹ and other characters right). */
function si_download($filename, array $rows)
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    foreach ($rows as $row) {
        fputcsv($out, $row, ',', '"', '');
    }
    fclose($out);
    exit();
}

/** Which of our columns a header cell means (also accepts the headings of the older products export). */
function si_column_key($heading)
{
    $h = strtolower(trim(preg_replace('/\s+/', ' ', str_replace(['_', '(₹)', '(rs)', '(inr)', '₹'], [' ', '', '', '', ''], (string) $heading))));
    $map = [
        'id' => 'id', 'product id' => 'id',
        'name' => 'name', 'product name' => 'name', 'product' => 'name', 'title' => 'name',
        'description' => 'description', 'details' => 'description',
        'price' => 'price', 'selling price' => 'price',
        'stock' => 'stock', 'stock quantity' => 'stock', 'quantity' => 'stock', 'qty' => 'stock',
        'category' => 'category', 'category name' => 'category',
    ];
    return $map[$h] ?? null;
}

$categories = store_categories($pdo);
$cat_by_name = [];
$cat_by_id = [];
foreach ($categories as $c) {
    $cat_by_name[mb_strtolower(trim($c['name']))] = (int) $c['id'];
    $cat_by_id[(int) $c['id']] = $c['name'];
}

/* ---------- Downloads ---------- */
if (isset($_GET['template'])) {
    si_download('products-template.csv', [
        SI_COLUMNS,
        ['', 'Cotton Tote Bag', 'Reusable cotton bag with inside pocket', '349', '25', $categories ? $categories[0]['name'] : ''],
    ]);
}
if (isset($_GET['export'])) {
    $stmt = $pdo->prepare('SELECT p.id, p.name, p.description, p.price, p.stock_quantity, c.name AS category
                           FROM products p LEFT JOIN categories c ON c.id = p.category_id
                           WHERE p.supplier_id = ? AND COALESCE(p.is_deleted, 0) = 0 ORDER BY p.id');
    $stmt->execute([$user_id]);
    $rows = [SI_COLUMNS];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $price = round((float) $p['price'], 2);
        $rows[] = [(int) $p['id'], si_cell($p['name']), si_cell((string) $p['description']),
                   floor($price) == $price ? (string) (int) $price : number_format($price, 2, '.', ''),
                   (int) $p['stock_quantity'], si_cell((string) $p['category'])];
    }
    $date = (string) $pdo->query('SELECT CURDATE()')->fetchColumn();
    si_download('my-products-' . $date . '.csv', $rows);
}

/**
 * Read and check an uploaded CSV file.
 * Returns ['rows' => [...], 'errors' => count, 'fatal' => text|null].
 * Each row: line, action (add|update), id, name, description, price, stock, category_id, category_label, problems[].
 */
function si_parse_file(PDO $pdo, $path, $seller_id, array $cat_by_name, array $cat_by_id)
{
    $text = (string) file_get_contents($path);
    if (strncmp($text, "\xEF\xBB\xBF", 3) === 0) {
        $text = substr($text, 3);
    }
    if (!mb_check_encoding($text, 'UTF-8')) {
        $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252'); // Excel's plain "CSV" on Windows
    }
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    if (trim($text) === '') {
        return ['rows' => [], 'errors' => 0, 'fatal' => 'The file is empty.'];
    }

    // Separator: whichever of , ; tab appears most in the first line
    $first = strtok($text, "\n");
    $delims = [',' => substr_count($first, ','), ';' => substr_count($first, ';'), "\t" => substr_count($first, "\t")];
    arsort($delims);
    $delim = (string) key($delims);

    $h = fopen('php://temp', 'r+');
    fwrite($h, $text);
    rewind($h);

    $header = fgetcsv($h, 0, $delim, '"', '');
    $cols = [];
    foreach ((array) $header as $i => $heading) {
        $key = si_column_key($heading);
        if ($key !== null && !isset($cols[$key])) {
            $cols[$key] = $i;
        }
    }
    $missing = array_diff(['name', 'price', 'stock'], array_keys($cols));
    if ($missing) {
        fclose($h);
        return ['rows' => [], 'errors' => 0, 'fatal' => 'The first line must name the columns. Missing: ' . implode(', ', $missing)
            . '. Download the template to see the layout.'];
    }

    $stmt = $pdo->prepare('SELECT id FROM products WHERE supplier_id = ? AND COALESCE(is_deleted, 0) = 0');
    $stmt->execute([(int) $seller_id]);
    $own = array_flip(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));

    $rows = [];
    $seen_ids = [];
    $errors = 0;
    $line = 1;
    while (($cells = fgetcsv($h, 0, $delim, '"', '')) !== false) {
        $line++;
        if ($cells === [null] || trim(implode('', array_map('strval', $cells))) === '') {
            continue; // blank line
        }
        if (count($rows) >= SI_MAX_ROWS) {
            fclose($h);
            return ['rows' => [], 'errors' => 0, 'fatal' => 'The file has more than ' . SI_MAX_ROWS . ' products. Please split it into smaller files.'];
        }
        $get = function ($key) use ($cells, $cols) {
            return isset($cols[$key], $cells[$cols[$key]]) ? si_uncell($cells[$cols[$key]]) : '';
        };
        $problems = [];
        $row = ['line' => $line, 'action' => 'add', 'id' => null, 'name' => $get('name'), 'description' => $get('description'),
                'price' => null, 'stock' => null, 'price_text' => $get('price'), 'stock_text' => $get('stock'),
                'category_id' => null, 'category_label' => '', 'category_given' => false];

        $id_text = $get('id');
        if ($id_text !== '') {
            if (!preg_match('/^\d+$/', $id_text)) {
                $problems[] = 'The id must be a product number, or empty for a new product';
            } elseif (!isset($own[(int) $id_text])) {
                $problems[] = 'Product #' . (int) $id_text . ' is not one of your products (leave the id empty to add a new one)';
            } elseif (isset($seen_ids[(int) $id_text])) {
                $problems[] = 'Product #' . (int) $id_text . ' is also on line ' . $seen_ids[(int) $id_text];
            } else {
                $row['id'] = (int) $id_text;
                $row['action'] = 'update';
                $seen_ids[(int) $id_text] = $line;
            }
        }

        if ($row['name'] === '') {
            $problems[] = 'Name is missing';
        } elseif (mb_strlen($row['name']) > SELLER_NAME_MAX) {
            $problems[] = 'Name is longer than ' . SELLER_NAME_MAX . ' characters';
        }
        if ($row['action'] === 'add' && $row['description'] === '') {
            $problems[] = 'Description is missing (needed for a new product)';
        } elseif (mb_strlen($row['description']) > 5000) {
            $problems[] = 'Description is longer than 5000 characters';
        }
        [$row['price'], $perr] = seller_parse_price($row['price_text']);
        if ($perr !== null) {
            $problems[] = $perr;
        }
        [$row['stock'], $serr] = seller_parse_stock($row['stock_text']);
        if ($serr !== null) {
            $problems[] = $serr;
        }

        $cat_text = $get('category');
        if ($cat_text !== '') {
            $row['category_given'] = true;
            if (preg_match('/^\d+$/', $cat_text) && isset($cat_by_id[(int) $cat_text])) {
                $row['category_id'] = (int) $cat_text;
            } elseif (isset($cat_by_name[mb_strtolower($cat_text)])) {
                $row['category_id'] = $cat_by_name[mb_strtolower($cat_text)];
            } else {
                $problems[] = 'Unknown category "' . $cat_text . '" (use one of: ' . implode(', ', $cat_by_id) . ')';
            }
            if ($row['category_id'] !== null) {
                $row['category_label'] = $cat_by_id[$row['category_id']];
            }
        }

        $row['problems'] = $problems;
        $errors += $problems ? 1 : 0;
        $rows[] = $row;
    }
    fclose($h);
    if (!$rows) {
        return ['rows' => [], 'errors' => 0, 'fatal' => 'The file has column names but no products under them.'];
    }
    return ['rows' => $rows, 'errors' => $errors, 'fatal' => null];
}

$step = 'upload';
$fatal = null;
$result = null;
$file_name = '';

/* ---------- Upload & check ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = isset($_POST['step']) && is_string($_POST['step']) ? $_POST['step'] : '';
    if (!csrf_valid()) {
        $fatal = 'Your session expired. Please reload the page and try again.';
    } elseif ($action === 'preview') {
        unset($_SESSION['seller_import']);
        $f = $_FILES['csv'] ?? null;
        $file_name = is_array($f) && isset($f['name']) && is_string($f['name']) ? basename($f['name']) : '';
        if (!is_array($f) || !isset($f['error']) || is_array($f['error']) || $f['error'] === UPLOAD_ERR_NO_FILE) {
            $fatal = 'Please choose a CSV file.';
        } elseif ($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE || (int) $f['size'] > SI_MAX_BYTES) {
            $fatal = 'The file is too big. The limit is 1 MB (about ' . SI_MAX_ROWS . ' products).';
        } elseif ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
            $fatal = 'The file could not be uploaded. Please try again.';
        } elseif (!preg_match('/\.(csv|txt)$/i', $file_name)) {
            $fatal = 'Please upload a .csv file. In Excel use File > Save As > "CSV UTF-8 (Comma delimited)".';
        } else {
            $result = si_parse_file($pdo, $f['tmp_name'], $user_id, $cat_by_name, $cat_by_id);
            $fatal = $result['fatal'];
            if ($fatal === null) {
                $step = 'preview';
                if ($result['errors'] === 0) {
                    $keep = [];
                    foreach ($result['rows'] as $r) {
                        $keep[] = ['action' => $r['action'], 'id' => $r['id'], 'name' => $r['name'], 'description' => $r['description'],
                                   'price' => $r['price'], 'stock' => $r['stock'], 'category_id' => $r['category_id'], 'category_given' => $r['category_given']];
                    }
                    $_SESSION['seller_import'] = ['token' => bin2hex(random_bytes(16)), 'seller' => $user_id, 'at' => time(),
                                                  'file' => $file_name, 'rows' => $keep];
                }
            }
        }
    } elseif ($action === 'confirm') {
        $job = $_SESSION['seller_import'] ?? null;
        $token = isset($_POST['import_token']) && is_string($_POST['import_token']) ? $_POST['import_token'] : '';
        if (!is_array($job) || (int) $job['seller'] !== $user_id || !hash_equals((string) $job['token'], $token) || time() - (int) $job['at'] > 1800) {
            unset($_SESSION['seller_import']);
            $fatal = 'This import has expired or was already done. Please upload the file again.';
        } else {
            try {
                $pdo->beginTransaction();
                $stmt = $pdo->prepare('SELECT id FROM products WHERE supplier_id = ? AND COALESCE(is_deleted, 0) = 0 FOR UPDATE');
                $stmt->execute([$user_id]);
                $own = array_flip(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
                $ins = $pdo->prepare('INSERT INTO products (name, description, price, stock_quantity, image, supplier_id, category_id) VALUES (?, ?, ?, ?, NULL, ?, ?)');
                $added = 0;
                $updated = 0;
                foreach ($job['rows'] as $r) {
                    if ($r['action'] === 'update') {
                        if (!isset($own[(int) $r['id']])) {
                            throw new RuntimeException('Product #' . (int) $r['id'] . ' was removed while you were importing. Nothing was imported.');
                        }
                        $set = ['name = ?', 'price = ?', 'stock_quantity = ?'];
                        $args = [$r['name'], $r['price'], $r['stock']];
                        if ($r['description'] !== '') {
                            $set[] = 'description = ?';
                            $args[] = $r['description'];
                        }
                        if ($r['category_given']) {
                            $set[] = 'category_id = ?';
                            $args[] = $r['category_id'];
                        }
                        $args[] = (int) $r['id'];
                        $args[] = $user_id;
                        $pdo->prepare('UPDATE products SET ' . implode(', ', $set) . ' WHERE id = ? AND supplier_id = ?')->execute($args);
                        $updated++;
                    } else {
                        $ins->execute([$r['name'], $r['description'], $r['price'], $r['stock'], $user_id, $r['category_id']]);
                        $added++;
                    }
                }
                $pdo->commit();
                unset($_SESSION['seller_import']);
                $msg = 'Import done: ' . $added . ' ' . ($added === 1 ? 'product' : 'products') . ' added, ' . $updated . ' updated.';
                if ($added > 0) {
                    $msg .= ' New products have no photo yet; add one with Edit.';
                }
                header('Location: supplier-products.php?sort=new&success=' . rawurlencode($msg));
                exit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('supplier-import: ' . $e->getMessage());
                $fatal = $e instanceof RuntimeException ? $e->getMessage() : 'Nothing was imported because of a database error. Please try again.';
            }
        }
    }
}

$job = $_SESSION['seller_import'] ?? null;
$counts = ['add' => 0, 'update' => 0, 'error' => 0];
if ($result && $result['rows']) {
    foreach ($result['rows'] as $r) {
        $counts[$r['problems'] ? 'error' : $r['action']]++;
    }
}
$footer_categories = $categories;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Import products - Seller Hub - ProStock</title>
    <?php store_head_assets(); ?>
    <?php seller_head_assets(); ?>
</head>
<body class="st-page">
    <a class="st-skip" href="#main">Skip to content</a>
    <?php include 'includes/navbar.php'; ?>

    <main id="main" class="st-main">
        <div class="st-container">
            <div class="st-page-head">
                <div>
                    <h1>Import products from CSV</h1>
                    <p>Add many products at once, or update prices and stock from a spreadsheet.</p>
                </div>
                <div class="sh-actions">
                    <a href="supplier-import.php?template=1" class="st-btn st-btn-outline"><i class="fas fa-file-arrow-down"></i> Template</a>
                    <a href="supplier-import.php?export=1" class="st-btn st-btn-outline"><i class="fas fa-file-export"></i> Export my products</a>
                </div>
            </div>

            <div class="si-steps" aria-label="Steps">
                <div class="si-step <?php echo $step === 'upload' ? 'on' : ''; ?>"><b>1</b><span><strong>Upload</strong><br>Your CSV file (up to <?php echo SI_MAX_ROWS; ?> products)</span></div>
                <div class="si-step <?php echo $step === 'preview' ? 'on' : ''; ?>"><b>2</b><span><strong>Check</strong><br>See every row before anything changes</span></div>
                <div class="si-step"><b>3</b><span><strong>Import</strong><br>All rows are saved together, or none</span></div>
            </div>

            <?php store_flash(); ?>
            <?php if ($fatal !== null): ?>
                <div class="st-alert st-alert-error" role="alert"><i class="fas fa-circle-exclamation"></i><span><?php echo store_e($fatal); ?></span></div>
            <?php endif; ?>

            <?php if ($step === 'preview' && $result): ?>
                <section class="st-card" aria-labelledby="pvTitle">
                    <div class="st-card-head">
                        <h2 id="pvTitle"><i class="fas fa-list-check"></i> Check <?php echo store_e($file_name); ?></h2>
                    </div>
                    <div class="si-summary">
                        <span class="si-tag add"><?php echo $counts['add']; ?> to add</span>
                        <span class="si-tag update"><?php echo $counts['update']; ?> to update</span>
                        <?php if ($counts['error']): ?><span class="si-tag error"><?php echo $counts['error']; ?> with problems</span><?php endif; ?>
                    </div>
                    <?php if ($counts['error']): ?>
                        <div class="st-alert st-alert-error" role="alert"><i class="fas fa-circle-exclamation"></i>
                            <span><strong>Nothing was imported.</strong> Fix the <?php echo $counts['error'] === 1 ? 'row' : 'rows'; ?> marked below in your file, then upload it again.</span></div>
                    <?php endif; ?>
                    <div class="si-preview">
                        <table class="st-table">
                            <thead><tr><th scope="col">Line</th><th scope="col">Action</th><th scope="col">Name</th><th scope="col" class="num">Price</th><th scope="col" class="num">Stock</th><th scope="col">Category</th><th scope="col">Description / problem</th></tr></thead>
                            <tbody>
                                <?php foreach ($result['rows'] as $r): $bad = (bool) $r['problems']; ?>
                                    <tr class="<?php echo $bad ? 'bad' : ''; ?>">
                                        <td><?php echo (int) $r['line']; ?></td>
                                        <td><?php if ($bad): ?><span class="si-tag error">Problem</span><?php elseif ($r['action'] === 'update'): ?><span class="si-tag update">Update #<?php echo (int) $r['id']; ?></span><?php else: ?><span class="si-tag add">Add</span><?php endif; ?></td>
                                        <td><?php echo store_e(mb_strimwidth($r['name'], 0, 60, '…')); ?></td>
                                        <td class="num"><?php echo $r['price'] !== null ? store_money($r['price']) : store_e($r['price_text']); ?></td>
                                        <td class="num"><?php echo $r['stock'] !== null ? (int) $r['stock'] : store_e($r['stock_text']); ?></td>
                                        <td><?php echo $r['category_label'] !== '' ? store_e($r['category_label']) : '<span class="sh-muted">' . ($r['action'] === 'update' ? 'unchanged' : 'none') . '</span>'; ?></td>
                                        <td>
                                            <?php if ($bad): ?>
                                                <span class="sp-err" style="margin:0"><?php echo store_e(implode('. ', $r['problems'])); ?>.</span>
                                            <?php else: ?>
                                                <div class="desc"><?php echo $r['description'] !== '' ? store_e($r['description']) : 'unchanged'; ?></div>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if (!$counts['error'] && is_array($job)): ?>
                        <form method="POST" action="supplier-import.php" class="sp-savebar" data-once style="position:static;box-shadow:none">
                            <?php echo csrf_field(); ?>
                            <input type="hidden" name="step" value="confirm">
                            <input type="hidden" name="import_token" value="<?php echo store_e($job['token']); ?>">
                            <span class="count">Ready: <?php echo $counts['add']; ?> to add, <?php echo $counts['update']; ?> to update</span>
                            <div class="btns">
                                <a href="supplier-import.php" class="st-btn st-btn-outline">Cancel</a>
                                <button type="submit" class="st-btn st-btn-primary"><i class="fas fa-file-import"></i> Import <?php echo count($result['rows']); ?> <?php echo count($result['rows']) === 1 ? 'product' : 'products'; ?></button>
                            </div>
                        </form>
                    <?php endif; ?>
                </section>
            <?php endif; ?>

            <?php if ($step === 'upload' || ($result && $counts['error'])): ?>
                <section class="st-card" aria-labelledby="upTitle">
                    <h2 id="upTitle"><i class="fas fa-upload"></i> <?php echo $step === 'preview' ? 'Upload the fixed file' : 'Upload a CSV file'; ?></h2>
                    <form method="POST" action="supplier-import.php" enctype="multipart/form-data" class="si-upload">
                        <?php echo csrf_field(); ?>
                        <input type="hidden" name="step" value="preview">
                        <input type="hidden" name="MAX_FILE_SIZE" value="<?php echo SI_MAX_BYTES; ?>">
                        <label class="st-sr" for="csvFile">CSV file</label>
                        <input type="file" id="csvFile" name="csv" accept=".csv,.txt,text/csv" required>
                        <button type="submit" class="st-btn st-btn-primary"><i class="fas fa-magnifying-glass"></i> Check file</button>
                    </form>
                    <p class="sh-muted" style="margin:.75rem 0 0">Nothing changes in your shop until you confirm on the next step.</p>
                </section>
            <?php endif; ?>

            <section class="st-card" aria-labelledby="colsTitle">
                <h2 id="colsTitle"><i class="fas fa-table-columns"></i> Columns</h2>
                <p class="sh-muted" style="margin:0 0 .75rem">The first line names the columns. Their order doesn't matter, and columns with other names are ignored.</p>
                <table class="st-table si-cols">
                    <tbody>
                        <tr><td>id</td><td>Empty for a new product. To update one of your products, its number (Export my products shows them).</td></tr>
                        <tr><td>name</td><td>Required. Up to <?php echo SELLER_NAME_MAX; ?> characters.</td></tr>
                        <tr><td>description</td><td>Required for new products. When updating, leave it empty to keep the current description.</td></tr>
                        <tr><td>price</td><td>Required. In rupees, for example 499 or 1299.50 (up to <?php echo store_money(SELLER_MAX_PRICE); ?>).</td></tr>
                        <tr><td>stock</td><td>Required. A whole number, 0 or more.</td></tr>
                        <tr><td>category</td><td>Optional. One of: <?php echo store_e(implode(', ', $cat_by_id)); ?>. When updating, leave it empty to keep the current category.</td></tr>
                    </tbody>
                </table>
                <p class="sh-muted" style="margin:.75rem 0 0"><i class="fas fa-image"></i> Photos can't be imported. After importing, add a photo to each new product with <strong>Edit</strong>.</p>
            </section>
        </div>
    </main>

    <?php include 'includes/footer.php'; ?>
</body>
</html>
