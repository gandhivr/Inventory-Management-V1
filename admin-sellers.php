<?php
// Admin: review seller stores. New stores start as "waiting for review"; their products only
// appear in the shop after an admin approves them. Rejections need a reason the seller can see.
require_once 'config/database.php';
require_once 'includes/admin.php';

$admin_id = admin_require_login();

// ---------- Actions (POST + CSRF, then back to the list) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $back = admin_safe_return($_POST['return'] ?? '', 'admin-sellers.php');
    if (!csrf_valid()) {
        header('Location: ' . store_url_with($back, 'error', 'Your session expired. Please try again.'));
        exit();
    }
    $seller_id = (isset($_POST['seller_id']) && is_scalar($_POST['seller_id'])) ? (int) $_POST['seller_id'] : 0;
    $decision = (isset($_POST['decision']) && is_string($_POST['decision'])) ? $_POST['decision'] : '';
    $note = (isset($_POST['note']) && is_string($_POST['note'])) ? $_POST['note'] : '';
    [$ok, $msg] = admin_review_seller($pdo, $seller_id, $decision, $note);
    header('Location: ' . store_url_with($back, $ok ? 'success' : 'error', $msg));
    exit();
}

// ---------- List ----------
$states = admin_approval_states();
$counts = ['pending' => 0, 'approved' => 0, 'rejected' => 0, 'all' => 0];
$sellers = [];
$load_error = false;

$tab = (isset($_GET['tab']) && is_string($_GET['tab']) && isset($counts[$_GET['tab']])) ? $_GET['tab'] : '';
$q = (isset($_GET['q']) && is_string($_GET['q'])) ? trim(mb_substr($_GET['q'], 0, 80)) : '';

try {
    foreach ($pdo->query("SELECT sp.approval_status, COUNT(*) AS n FROM users u JOIN supplier_profile sp ON sp.user_id = u.id
                          WHERE u.role = 'supplier' GROUP BY sp.approval_status") as $row) {
        $counts[$row['approval_status']] = (int) $row['n'];
        $counts['all'] += (int) $row['n'];
    }
    if ($tab === '') {
        $tab = $counts['pending'] > 0 ? 'pending' : 'all';
    }

    $where = ["u.role = 'supplier'"];
    $params = [];
    if ($tab !== 'all') {
        $where[] = 'sp.approval_status = ?';
        $params[] = $tab;
    }
    if ($q !== '') {
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $where[] = '(sp.company_name LIKE ? OR u.username LIKE ? OR u.email LIKE ?)';
        array_push($params, $like, $like, $like);
    }
    $stmt = $pdo->prepare("
        SELECT u.id, u.username, u.email, u.status, u.created_at,
               COALESCE(NULLIF(sp.company_name, ''), u.username) AS store_name,
               sp.address, sp.phone, sp.approval_status, sp.reviewed_at, sp.review_note,
               rv.username AS reviewed_by_name,
               (SELECT COUNT(*) FROM products p WHERE p.supplier_id = u.id AND COALESCE(p.is_deleted, 0) = 0) AS products,
               (SELECT COUNT(*) FROM products p WHERE p.supplier_id = u.id AND COALESCE(p.is_deleted, 0) = 0 AND p.is_hidden = 1) AS hidden_products
        FROM users u
        JOIN supplier_profile sp ON sp.user_id = u.id
        LEFT JOIN users rv ON rv.id = sp.reviewed_by
        WHERE " . implode(' AND ', $where) . "
        ORDER BY FIELD(sp.approval_status, 'pending', 'rejected', 'approved'), u.created_at DESC, u.id DESC
        LIMIT 200
    ");
    $stmt->execute($params);
    $sellers = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('admin-sellers: ' . $e->getMessage());
    $load_error = true;
}

$tabs = ['pending' => 'Waiting for review', 'approved' => 'Approved', 'rejected' => 'Rejected', 'all' => 'All sellers'];
$self = 'admin-sellers.php?tab=' . $tab . ($q !== '' ? '&q=' . rawurlencode($q) : '');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sellers - Admin - ProStock</title>
    <?php store_head_assets(); ?>
    <?php admin_head_assets(); ?>
</head>
<body class="st-page">
    <a class="st-skip" href="#main">Skip to content</a>
    <?php include 'includes/navbar.php'; ?>

    <main id="main" class="st-main">
        <div class="st-container">
            <div class="st-page-head">
                <div>
                    <h1>Sellers</h1>
                    <p>New stores wait here until you approve them. Their products only appear in the shop after approval.</p>
                </div>
            </div>

            <?php store_flash(); ?>
            <?php if ($load_error): ?>
                <div class="st-alert st-alert-error" role="alert"><i class="fas fa-circle-exclamation"></i><span>The seller list could not be loaded. Please refresh the page.</span></div>
            <?php endif; ?>

            <div class="so-toolbar">
                <nav class="od-tabs" aria-label="Filter sellers">
                    <?php foreach ($tabs as $key => $label): ?>
                        <a href="admin-sellers.php?tab=<?php echo $key; ?><?php echo $q !== '' ? '&amp;q=' . store_e(rawurlencode($q)) : ''; ?>" class="<?php echo $tab === $key ? 'active' : ''; ?>"<?php echo $tab === $key ? ' aria-current="page"' : ''; ?>>
                            <?php echo $label; ?> <span class="n"><?php echo $counts[$key]; ?></span>
                        </a>
                    <?php endforeach; ?>
                </nav>
                <form class="so-search" method="GET" action="admin-sellers.php" role="search">
                    <input type="hidden" name="tab" value="<?php echo store_e($tab); ?>">
                    <label class="st-sr" for="adQ">Search sellers</label>
                    <input type="search" id="adQ" name="q" class="st-input" placeholder="Store, username or email" value="<?php echo store_e($q); ?>">
                    <button type="submit" class="st-btn st-btn-outline" aria-label="Search"><i class="fas fa-magnifying-glass"></i></button>
                </form>
            </div>

            <?php if (!$sellers && !$load_error): ?>
                <div class="st-empty">
                    <i class="fas fa-store"></i>
                    <?php if ($tab === 'pending' && $q === ''): ?>
                        <h2>No stores waiting</h2>
                        <p>New seller sign-ups will appear here for review.</p>
                    <?php else: ?>
                        <h2>No sellers found</h2>
                        <p>Try another tab or search.</p>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <div class="ad-list">
                <?php foreach ($sellers as $s):
                    $state = $states[$s['approval_status']] ?? $states['pending'];
                    $initial = mb_strtoupper(mb_substr($s['store_name'], 0, 1));
                    ?>
                    <article class="ad-seller st-card" id="seller-<?php echo (int) $s['id']; ?>">
                        <div class="ad-seller-main">
                            <span class="ad-avatar" aria-hidden="true"><?php echo store_e($initial); ?></span>
                            <div class="ad-seller-info">
                                <h2><?php echo store_e($s['store_name']); ?></h2>
                                <p class="sh-muted">
                                    <i class="fas fa-user"></i> <?php echo store_e($s['username']); ?>
                                    &middot; <i class="fas fa-envelope"></i> <?php echo store_e($s['email']); ?>
                                    <?php if (trim((string) $s['phone']) !== ''): ?>&middot; <i class="fas fa-phone"></i> <?php echo store_e($s['phone']); ?><?php endif; ?>
                                </p>
                                <p class="sh-muted">
                                    <i class="fas fa-location-dot"></i>
                                    <?php echo trim((string) $s['address']) !== '' ? store_e($s['address']) : '<span class="ad-warn">No dispatch address yet</span>'; ?>
                                </p>
                                <p class="ad-facts">
                                    <span><strong><?php echo (int) $s['products']; ?></strong> product<?php echo (int) $s['products'] === 1 ? '' : 's'; ?></span>
                                    <?php if ((int) $s['hidden_products'] > 0): ?><span><strong><?php echo (int) $s['hidden_products']; ?></strong> hidden</span><?php endif; ?>
                                    <span>Joined <?php echo store_e(date('j M Y', strtotime($s['created_at']))); ?></span>
                                    <?php if ($s['status'] !== 'active'): ?><span class="sh-pill out">Account <?php echo store_e($s['status'] ?: 'inactive'); ?></span><?php endif; ?>
                                </p>
                            </div>
                        </div>

                        <div class="ad-seller-side">
                            <span class="sh-pill <?php echo $state['pill']; ?>"><?php echo $state['label']; ?></span>
                            <?php if ($s['reviewed_at']): ?>
                                <?php $auto = (strpos((string) $s['review_note'], 'Approved automatically') === 0); ?>
                                <p class="sh-muted ad-review">
                                    <?php if ($auto): ?>
                                        Approved automatically (store existed before approvals)
                                    <?php else: ?>
                                        <?php echo $s['approval_status'] === 'pending' ? 'Set back' : 'Reviewed'; ?>
                                        <?php echo store_e(admin_time_ago($s['reviewed_at'])); ?><?php echo $s['reviewed_by_name'] ? ' by ' . store_e($s['reviewed_by_name']) : ''; ?>
                                        <?php if (trim((string) $s['review_note']) !== ''): ?><br><q><?php echo store_e($s['review_note']); ?></q><?php endif; ?>
                                    <?php endif; ?>
                                </p>
                            <?php endif; ?>

                            <div class="ad-actions">
                                <?php if ($s['approval_status'] !== 'approved'): ?>
                                    <form method="POST" action="admin-sellers.php" data-once>
                                        <?php echo csrf_field(); ?>
                                        <input type="hidden" name="seller_id" value="<?php echo (int) $s['id']; ?>">
                                        <input type="hidden" name="decision" value="approve">
                                        <input type="hidden" name="return" value="<?php echo store_e($self); ?>">
                                        <button type="submit" class="st-btn st-btn-sm st-btn-primary"><i class="fas fa-check"></i> Approve</button>
                                    </form>
                                <?php endif; ?>
                                <?php if ($s['approval_status'] !== 'pending'): ?>
                                    <form method="POST" action="admin-sellers.php" data-once data-confirm="Set <?php echo store_e($s['store_name']); ?> back to waiting for review? Its products leave the shop until approved again.">
                                        <?php echo csrf_field(); ?>
                                        <input type="hidden" name="seller_id" value="<?php echo (int) $s['id']; ?>">
                                        <input type="hidden" name="decision" value="pending">
                                        <input type="hidden" name="return" value="<?php echo store_e($self); ?>">
                                        <button type="submit" class="st-btn st-btn-sm st-btn-outline"><i class="fas fa-rotate-left"></i> Back to review</button>
                                    </form>
                                <?php endif; ?>
                            </div>

                            <?php if ($s['approval_status'] !== 'rejected'): ?>
                                <details class="ad-reject">
                                    <summary class="st-btn st-btn-sm st-btn-danger"><i class="fas fa-xmark"></i> Reject&hellip;</summary>
                                    <form method="POST" action="admin-sellers.php" data-once>
                                        <?php echo csrf_field(); ?>
                                        <input type="hidden" name="seller_id" value="<?php echo (int) $s['id']; ?>">
                                        <input type="hidden" name="decision" value="reject">
                                        <input type="hidden" name="return" value="<?php echo store_e($self); ?>">
                                        <label for="note-<?php echo (int) $s['id']; ?>">Reason (the seller sees this)</label>
                                        <input type="text" id="note-<?php echo (int) $s['id']; ?>" name="note" class="st-input" maxlength="255" required placeholder="e.g. Please add a real dispatch address">
                                        <button type="submit" class="st-btn st-btn-sm st-btn-danger">Reject store</button>
                                    </form>
                                </details>
                            <?php endif; ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        </div>
    </main>

    <?php include 'includes/footer.php'; ?>
</body>
</html>
