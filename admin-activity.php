<?php
// Admin: activity log. Who did what and when: store approvals, hidden products, order status
// changes, user changes and sign-ins. Read-only; filters and pages work through the URL.
require_once 'config/database.php';
require_once 'includes/admin.php';

admin_require_login();

$groups = [
    'all'     => ['label' => 'Everything', 'prefix' => ''],
    'seller'  => ['label' => 'Stores',     'prefix' => 'seller.'],
    'product' => ['label' => 'Products',   'prefix' => 'product.'],
    'order'   => ['label' => 'Orders',     'prefix' => 'order.'],
    'user'    => ['label' => 'Users',      'prefix' => 'user.'],
    'auth'    => ['label' => 'Sign-ins',   'prefix' => 'auth.'],
];
$periods = ['7' => 'Last 7 days', '30' => 'Last 30 days', '90' => 'Last 90 days', 'all' => 'All time'];

$group = (isset($_GET['type']) && is_string($_GET['type']) && isset($groups[$_GET['type']])) ? $_GET['type'] : 'all';
$period = (isset($_GET['period']) && is_string($_GET['period']) && isset($periods[$_GET['period']])) ? $_GET['period'] : '30';
$who = (isset($_GET['who']) && is_string($_GET['who'])) ? trim(mb_substr($_GET['who'], 0, 60)) : '';
$page = (isset($_GET['page']) && is_scalar($_GET['page'])) ? max(1, (int) $_GET['page']) : 1;
$per_page = 30;

$where = ['1 = 1'];
$params = [];
if ($groups[$group]['prefix'] !== '') {
    $where[] = 'action LIKE ?';
    $params[] = $groups[$group]['prefix'] . '%';
}
if ($period !== 'all') {
    $where[] = 'created_at >= NOW() - INTERVAL ' . (int) $period . ' DAY';
}
if ($who !== '') {
    $where[] = 'actor_name LIKE ?';
    $params[] = '%' . addcslashes($who, '%_\\') . '%';
}
$where_sql = implode(' AND ', $where);

$rows = [];
$total = 0;
$load_error = false;
try {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM activity_log WHERE $where_sql");
    $stmt->execute($params);
    $total = (int) $stmt->fetchColumn();
    $pages = max(1, (int) ceil($total / $per_page));
    $page = min($page, $pages);

    $stmt = $pdo->prepare("SELECT * FROM activity_log WHERE $where_sql ORDER BY created_at DESC, id DESC LIMIT $per_page OFFSET " . (($page - 1) * $per_page));
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('admin-activity: ' . $e->getMessage());
    $load_error = true;
    $pages = 1;
}

/** This page's URL with some filters changed (defaults left out). */
function aa_url(array $over)
{
    global $group, $period, $who;
    $p = array_merge(['type' => $group, 'period' => $period, 'who' => $who, 'page' => 1], $over);
    $q = [];
    if ($p['type'] !== 'all') { $q['type'] = $p['type']; }
    if ($p['period'] !== '30') { $q['period'] = $p['period']; }
    if ($p['who'] !== '') { $q['who'] = $p['who']; }
    if ((int) $p['page'] > 1) { $q['page'] = (int) $p['page']; }
    return 'admin-activity.php' . ($q ? '?' . http_build_query($q) : '');
}

/** Link to the record a log line is about, when there is a page for it. */
function aa_target_link(array $r)
{
    $id = (int) $r['target_id'];
    if ($id <= 0) {
        return '';
    }
    switch ($r['target_type']) {
        case 'order':
            return '<a href="order-details.php?id=' . $id . '">Order #' . $id . '</a>';
        case 'product':
            return '<span>Product #' . $id . '</span>';
        case 'user':
            if (strpos($r['action'], 'seller.') === 0) {
                return '<a href="admin-sellers.php?tab=all#seller-' . $id . '">Seller #' . $id . '</a>';
            }
            return '<a href="manage-users.php">User #' . $id . '</a>';
    }
    return '';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Activity log - Admin - ProStock</title>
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
                    <h1>Activity log</h1>
                    <p>Who did what, and when: store approvals, hidden products, order changes, user changes and sign-ins.</p>
                </div>
            </div>

            <?php store_flash(); ?>
            <?php if ($load_error): ?>
                <div class="st-alert st-alert-error" role="alert"><i class="fas fa-circle-exclamation"></i><span>The activity log could not be loaded. Has <code>database/phase4-admin.sql</code> been run?</span></div>
            <?php endif; ?>

            <div class="so-toolbar">
                <nav class="od-tabs" aria-label="Type of activity">
                    <?php foreach ($groups as $key => $g): ?>
                        <a href="<?php echo store_e(aa_url(['type' => $key])); ?>" class="<?php echo $group === $key ? 'active' : ''; ?>"<?php echo $group === $key ? ' aria-current="page"' : ''; ?>><?php echo $g['label']; ?></a>
                    <?php endforeach; ?>
                </nav>
                <form class="so-search ad-filter" method="GET" action="admin-activity.php" role="search">
                    <?php if ($group !== 'all'): ?><input type="hidden" name="type" value="<?php echo store_e($group); ?>"><?php endif; ?>
                    <label class="st-sr" for="aaPeriod">Period</label>
                    <select id="aaPeriod" name="period" class="st-select">
                        <?php foreach ($periods as $key => $label): ?>
                            <option value="<?php echo $key; ?>"<?php echo $period === (string) $key ? ' selected' : ''; ?>><?php echo $label; ?></option>
                        <?php endforeach; ?>
                    </select>
                    <label class="st-sr" for="aaWho">Person</label>
                    <input type="search" id="aaWho" name="who" class="st-input" placeholder="Person (username)" value="<?php echo store_e($who); ?>">
                    <button type="submit" class="st-btn st-btn-outline" aria-label="Filter"><i class="fas fa-magnifying-glass"></i></button>
                </form>
            </div>

            <?php if (!$rows && !$load_error): ?>
                <div class="st-empty">
                    <i class="fas fa-clock-rotate-left"></i>
                    <h2>Nothing logged here yet</h2>
                    <p>Try a longer period or another type.</p>
                </div>
            <?php else: ?>
                <p class="sh-muted ad-count"><?php echo $total; ?> entr<?php echo $total === 1 ? 'y' : 'ies'; ?> &middot; newest first</p>
                <ol class="ad-log st-card">
                    <?php foreach ($rows as $r):
                        $fail = $r['action'] === 'auth.login_failed';
                        ?>
                        <li class="ad-log-row<?php echo $fail ? ' is-warn' : ''; ?>">
                            <span class="ad-log-icon" aria-hidden="true"><i class="fas <?php echo store_e(activity_icon($r['action'])); ?>"></i></span>
                            <div class="ad-log-body">
                                <p class="ad-log-what">
                                    <strong><?php echo store_e(activity_label($r['action'])); ?></strong>
                                    <?php $link = aa_target_link($r); echo $link !== '' ? '&middot; ' . $link : ''; ?>
                                </p>
                                <?php if (trim((string) $r['details']) !== ''): ?>
                                    <p class="ad-log-details"><?php echo store_e($r['details']); ?></p>
                                <?php endif; ?>
                                <p class="sh-muted ad-log-meta">
                                    <?php if ($r['actor_name'] !== ''): ?>
                                        <i class="fas fa-user"></i> <?php echo store_e($r['actor_name']); ?><?php echo $r['actor_role'] !== '' ? ' (' . store_e($r['actor_role']) . ')' : ''; ?> &middot;
                                    <?php endif; ?>
                                    <time datetime="<?php echo store_e(date('c', strtotime($r['created_at']))); ?>" title="<?php echo store_e(date('j M Y, g:i:s A', strtotime($r['created_at']))); ?>"><?php echo store_e(admin_time_ago($r['created_at'])); ?></time>
                                    <?php if ($r['ip'] !== ''): ?>&middot; IP <?php echo store_e($r['ip']); ?><?php endif; ?>
                                </p>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ol>

                <?php if ($pages > 1): ?>
                    <nav class="st-pager" aria-label="Pages">
                        <?php if ($page > 1): ?><a href="<?php echo store_e(aa_url(['page' => $page - 1])); ?>" rel="prev"><i class="fas fa-chevron-left"></i> Newer</a><?php endif; ?>
                        <span>Page <?php echo $page; ?> of <?php echo $pages; ?></span>
                        <?php if ($page < $pages): ?><a href="<?php echo store_e(aa_url(['page' => $page + 1])); ?>" rel="next">Older <i class="fas fa-chevron-right"></i></a><?php endif; ?>
                    </nav>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </main>

    <?php include 'includes/footer.php'; ?>
</body>
</html>
