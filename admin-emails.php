<?php
// Admin: email log. Every email the shop sent (or tried to send): welcome, order confirmations,
// seller order notices, order status updates, store approvals and test emails.
// Preview each email, retry failed ones and send a test email to check the SMTP settings.
require_once 'config/database.php';
require_once 'includes/admin.php';
require_once 'includes/mailer.php';

admin_require_login();

$statuses = [
    'all'    => 'All',
    'sent'   => 'Sent',
    'failed' => 'Failed',
    'queued' => 'Queued',
    'logged' => 'Logged only',
];
$templates = mailer_templates();

/** Only our own page may be the target of the redirect after a POST. */
function ae_safe_return($url)
{
    $url = is_string($url) ? trim($url) : '';
    return preg_match('/^admin-emails\.php(\?[A-Za-z0-9_\-.%=&+@]*)?$/', $url) ? $url : 'admin-emails.php';
}

// ---------- Actions (POST + CSRF, then back to the list) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $back = ae_safe_return($_POST['return'] ?? '');
    if (!csrf_valid()) {
        header('Location: ' . store_url_with($back, 'error', 'Your session expired. Please try again.'));
        exit();
    }
    $action = (isset($_POST['action']) && is_string($_POST['action'])) ? $_POST['action'] : '';
    try {
        if ($action === 'retry') {
            $id = (isset($_POST['id']) && is_scalar($_POST['id'])) ? (int) $_POST['id'] : 0;
            [$ok, $msg] = mailer_retry($pdo, $id);
        } elseif ($action === 'test') {
            $to = (isset($_POST['to']) && is_string($_POST['to'])) ? trim($_POST['to']) : '';
            [$ok, $msg] = mailer_send_test($pdo, $to);
        } else {
            [$ok, $msg] = [false, 'Unknown action.'];
        }
    } catch (Throwable $e) {
        error_log('admin-emails: ' . $e->getMessage());
        [$ok, $msg] = [false, 'That did not work. Has database/phase5-email.sql been run?'];
    }
    header('Location: ' . store_url_with($back, $ok ? 'success' : 'error', $msg));
    exit();
}

// ---------- Filters ----------
$status = (isset($_GET['status']) && is_string($_GET['status']) && isset($statuses[$_GET['status']])) ? $_GET['status'] : 'all';
$template = (isset($_GET['template']) && is_string($_GET['template']) && isset($templates[$_GET['template']])) ? $_GET['template'] : '';
$q = (isset($_GET['q']) && is_string($_GET['q'])) ? trim(mb_substr($_GET['q'], 0, 100)) : '';
$page = (isset($_GET['page']) && is_scalar($_GET['page'])) ? max(1, (int) $_GET['page']) : 1;
$view_id = (isset($_GET['view']) && is_scalar($_GET['view'])) ? (int) $_GET['view'] : 0;
$per_page = 30;

$where = ['1 = 1'];
$params = [];
if ($status !== 'all') {
    $where[] = 'status = ?';
    $params[] = $status;
}
if ($template !== '') {
    $where[] = 'template = ?';
    $params[] = $template;
}
if ($q !== '') {
    $where[] = '(to_email LIKE ? OR to_name LIKE ?)';
    $like = '%' . addcslashes($q, '%_\\') . '%';
    $params[] = $like;
    $params[] = $like;
}
$where_sql = implode(' AND ', $where);

$rows = [];
$total = 0;
$pages = 1;
$counts = [];
$viewed = null;
$load_error = false;
try {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM email_log WHERE $where_sql");
    $stmt->execute($params);
    $total = (int) $stmt->fetchColumn();
    $pages = max(1, (int) ceil($total / $per_page));
    $page = min($page, $pages);

    $stmt = $pdo->prepare("SELECT id, to_email, to_name, subject, template, related_type, related_id, status, error, attempts, created_at, sent_at,
                                  (status = 'queued' AND created_at < NOW() - INTERVAL 10 MINUTE) AS is_stuck
                           FROM email_log WHERE $where_sql ORDER BY created_at DESC, id DESC LIMIT $per_page OFFSET " . (($page - 1) * $per_page));
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($pdo->query('SELECT status, COUNT(*) AS n FROM email_log GROUP BY status')->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $counts[$c['status']] = (int) $c['n'];
    }
    if ($view_id > 0) {
        $stmt = $pdo->prepare("SELECT *, (status = 'queued' AND created_at < NOW() - INTERVAL 10 MINUTE) AS is_stuck FROM email_log WHERE id = ?");
        $stmt->execute([$view_id]);
        $viewed = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }
} catch (PDOException $e) {
    error_log('admin-emails: ' . $e->getMessage());
    $load_error = true;
}

$cfg = mailer_config();

/** This page's URL with some filters changed (defaults left out). */
function ae_url(array $over)
{
    global $status, $template, $q, $page;
    $p = array_merge(['status' => $status, 'template' => $template, 'q' => $q, 'page' => $page, 'view' => 0], $over);
    $out = [];
    if ($p['status'] !== 'all') { $out['status'] = $p['status']; }
    if ($p['template'] !== '') { $out['template'] = $p['template']; }
    if ($p['q'] !== '') { $out['q'] = $p['q']; }
    if ((int) $p['page'] > 1) { $out['page'] = (int) $p['page']; }
    if ((int) $p['view'] > 0) { $out['view'] = (int) $p['view']; }
    return 'admin-emails.php' . ($out ? '?' . http_build_query($out) : '');
}

/** Coloured status pill. */
function ae_status_pill($s)
{
    $map = [
        'sent'   => ['in', 'fa-circle-check', 'Sent'],
        'failed' => ['out', 'fa-circle-xmark', 'Failed'],
        'queued' => ['low', 'fa-hourglass-half', 'Queued'],
        'logged' => ['', 'fa-file-lines', 'Logged only'],
    ];
    [$cls, $icon, $label] = $map[$s] ?? ['', 'fa-circle-info', (string) $s];
    $style = $cls === '' ? ' style="background:#f1f5f9;color:#475569;border-color:#e2e8f0"' : '';
    return '<span class="sh-pill ' . $cls . '"' . $style . '><i class="fas ' . $icon . '" aria-hidden="true"></i> ' . store_e($label) . '</span>';
}

/** Link to what the email is about (an order or a user). */
function ae_related_link(array $r)
{
    $id = (int) $r['related_id'];
    if ($id <= 0) {
        return '';
    }
    if ($r['related_type'] === 'order') {
        return '<a href="order-details.php?id=' . $id . '">Order #' . $id . '</a>';
    }
    if ($r['related_type'] === 'user') {
        return strpos((string) $r['template'], 'seller') === 0 || $r['template'] === 'welcome_seller'
            ? '<a href="admin-sellers.php?tab=all#seller-' . $id . '">Seller #' . $id . '</a>'
            : '<span>User #' . $id . '</span>';
    }
    return '';
}

/** Retry button for failed (or stuck) emails. */
function ae_retry_form(array $r, $return)
{
    if (!($r['status'] === 'failed' || (int) ($r['is_stuck'] ?? 0) === 1)) {
        return '';
    }
    return '<form method="POST" action="admin-emails.php" class="so-action">' . csrf_field()
        . '<input type="hidden" name="action" value="retry"><input type="hidden" name="id" value="' . (int) $r['id'] . '">'
        . '<input type="hidden" name="return" value="' . store_e($return) . '">'
        . '<button type="submit" class="st-btn st-btn-sm st-btn-outline"><i class="fas fa-rotate-right"></i> Retry</button></form>';
}

$source_label = ['env' => 'environment variable', 'file' => 'config/mail-secrets.php', 'default' => 'default'];
$here = ae_url(['view' => $view_id]);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Emails - Admin - ProStock</title>
    <?php store_head_assets(); ?>
    <?php admin_head_assets(); ?>
    <style>
        .ae-top { display: grid; grid-template-columns: minmax(0, 1.4fr) minmax(0, 1fr); gap: 1.25rem; margin-bottom: 1.25rem; align-items: start; }
        .ae-top .st-card { margin: 0; }
        .ae-settings { display: grid; grid-template-columns: max-content minmax(0, 1fr); gap: .35rem 1rem; margin: .5rem 0 0; font-size: .86rem; }
        .ae-settings dt { color: var(--st-muted, #64748b); font-weight: 600; }
        .ae-settings dd { margin: 0; overflow-wrap: anywhere; }
        .ae-settings small { color: var(--st-muted, #64748b); }
        .ae-test { display: flex; gap: .5rem; flex-wrap: wrap; margin-top: .6rem; }
        .ae-test .st-input { flex: 1; min-width: 200px; }
        .ae-table td { vertical-align: top; }
        .ae-table .ae-to strong { display: block; font-size: .86rem; }
        .ae-table .ae-to span, .ae-table .ae-sub small { display: block; color: var(--st-muted, #64748b); font-size: .78rem; overflow-wrap: anywhere; }
        .ae-table .ae-sub a { font-weight: 600; color: var(--st-text, #0f172a); text-decoration: none; }
        .ae-table .ae-sub a:hover { color: var(--st-primary, #2563eb); }
        .ae-err { display: block; color: #b91c1c; font-size: .78rem; margin-top: .25rem; overflow-wrap: anywhere; }
        .ae-table tr.is-viewed td { background: #eff6ff; }
        .ae-preview { margin-bottom: 1.25rem; }
        .ae-preview-head { display: flex; gap: 1rem; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; margin-bottom: .75rem; }
        .ae-preview-head h2 { margin: 0 0 .25rem; font-size: 1.05rem; }
        .ae-preview-head p { margin: 0; font-size: .84rem; color: var(--st-text-2, #334155); overflow-wrap: anywhere; }
        .ae-frame { display: block; width: 100%; height: 760px; border: 1px solid var(--st-border, #e5e9f0); border-radius: 10px; background: #f1f5f9; }
        .ae-text { white-space: pre-wrap; font-size: .82rem; background: #f8fafc; border: 1px solid var(--st-border, #e5e9f0); border-radius: 10px; padding: .8rem; max-height: 420px; overflow: auto; margin: .5rem 0 0; }
        .ae-scroll { overflow-x: auto; }
        @media (max-width: 900px) { .ae-top { grid-template-columns: minmax(0, 1fr); } .ae-frame { height: 600px; } }
    </style>
</head>
<body class="st-page">
    <a class="st-skip" href="#main">Skip to content</a>
    <?php include 'includes/navbar.php'; ?>

    <main id="main" class="st-main">
        <div class="st-container">
            <div class="st-page-head">
                <div>
                    <h1>Emails</h1>
                    <p>Every email the shop sends: welcome emails, order confirmations, seller order notices, status updates and store approvals.</p>
                </div>
            </div>

            <?php store_flash(); ?>
            <?php if ($load_error): ?>
                <div class="st-alert st-alert-error" role="alert"><i class="fas fa-circle-exclamation"></i><span>The email log could not be loaded. Has <code>database/phase5-email.sql</code> been run?</span></div>
            <?php endif; ?>

            <div class="ae-top">
                <section class="st-card" aria-labelledby="aeSetTitle">
                    <h2 id="aeSetTitle"><i class="fas fa-gear"></i> Email settings</h2>
                    <?php if ($cfg['driver'] === 'log'): ?>
                        <div class="st-alert st-alert-info"><i class="fas fa-circle-info"></i><span><strong>Log only:</strong> emails are saved below but not sent, because no SMTP password is set (or MAIL_DRIVER is log). See <code>config/mail-secrets.example.php</code>.</span></div>
                    <?php endif; ?>
                    <?php foreach ($cfg['problems'] as $problem): ?>
                        <div class="st-alert st-alert-warn"><i class="fas fa-triangle-exclamation"></i><span><?php echo store_e($problem); ?></span></div>
                    <?php endforeach; ?>
                    <dl class="ae-settings">
                        <dt>Driver</dt>
                        <dd><strong><?php echo store_e($cfg['driver']); ?></strong> <small>(<?php echo $cfg['driver'] === 'smtp' ? 'emails are sent' : 'saved here only'; ?>)</small></dd>
                        <dt>SMTP server</dt>
                        <dd><?php echo store_e($cfg['host'] . ':' . $cfg['port']); ?> &middot; <?php echo store_e($cfg['encryption'] === 'tls' ? 'STARTTLS' : ($cfg['encryption'] === 'ssl' ? 'SSL/TLS' : 'no encryption (local test only)')); ?></dd>
                        <dt>Username</dt>
                        <dd><?php echo $cfg['username'] !== '' ? store_e($cfg['username']) : '<small>not set</small>'; ?></dd>
                        <dt>Password</dt>
                        <dd><?php echo $cfg['password_set'] ? '<span class="sh-pill in"><i class="fas fa-check"></i> set</span> <small>(from ' . store_e($source_label[$cfg['source']['SMTP_PASSWORD']] ?? '') . ')</small>' : '<span class="sh-pill out"><i class="fas fa-xmark"></i> not set</span>'; ?></dd>
                        <dt>From</dt>
                        <dd><?php echo store_e($cfg['from_name'] . ' <' . $cfg['from'] . '>'); ?></dd>
                        <dt>Links in emails</dt>
                        <dd><?php echo store_e($cfg['app_url']); ?> <small>(<?php echo store_e($cfg['source']['APP_URL'] === 'default' ? 'from this page\'s address; set APP_URL on the live site' : $source_label[$cfg['source']['APP_URL']]); ?>)</small></dd>
                    </dl>
                </section>

                <section class="st-card" aria-labelledby="aeTestTitle">
                    <h2 id="aeTestTitle"><i class="fas fa-paper-plane"></i> Send a test email</h2>
                    <p class="sh-muted">Sends one email right now and tells you whether the SMTP settings work.</p>
                    <form method="POST" action="admin-emails.php" class="ae-test">
                        <?php echo csrf_field(); ?>
                        <input type="hidden" name="action" value="test">
                        <input type="hidden" name="return" value="<?php echo store_e(ae_url(['page' => 1, 'view' => 0])); ?>">
                        <label class="st-sr" for="aeTo">Send to</label>
                        <input type="email" id="aeTo" name="to" class="st-input" required maxlength="254" placeholder="you@example.com" autocomplete="email">
                        <button type="submit" class="st-btn st-btn-primary" data-busy="Sending..."><i class="fas fa-paper-plane"></i> Send test</button>
                    </form>
                    <p class="sh-muted" style="margin-top:.75rem">
                        <?php echo (int) ($counts['sent'] ?? 0); ?> sent &middot; <?php echo (int) ($counts['failed'] ?? 0); ?> failed &middot;
                        <?php echo (int) ($counts['queued'] ?? 0); ?> queued &middot; <?php echo (int) ($counts['logged'] ?? 0); ?> logged only
                    </p>
                </section>
            </div>

            <?php if ($viewed): ?>
                <section class="st-card ae-preview" aria-labelledby="aePrevTitle" id="preview">
                    <div class="ae-preview-head">
                        <div>
                            <h2 id="aePrevTitle"><?php echo store_e($viewed['subject']); ?></h2>
                            <p>To <?php echo store_e(trim($viewed['to_name'] . ' <' . $viewed['to_email'] . '>')); ?>
                                &middot; <?php echo store_e($templates[$viewed['template']] ?? $viewed['template']); ?>
                                &middot; <?php echo store_e(date('j M Y, g:i:s A', strtotime($viewed['created_at']))); ?>
                                <?php $link = ae_related_link($viewed); echo $link !== '' ? '&middot; ' . $link : ''; ?></p>
                            <p style="margin-top:.35rem"><?php echo ae_status_pill($viewed['status']); ?>
                                <?php if ($viewed['sent_at']): ?><span class="sh-muted">sent <?php echo store_e(date('j M Y, g:i:s A', strtotime($viewed['sent_at']))); ?></span><?php endif; ?>
                                <?php if ((int) $viewed['attempts'] > 0): ?><span class="sh-muted">&middot; <?php echo (int) $viewed['attempts']; ?> attempt<?php echo (int) $viewed['attempts'] === 1 ? '' : 's'; ?></span><?php endif; ?>
                                <?php if ($viewed['error'] !== ''): ?><span class="ae-err"><?php echo store_e($viewed['error']); ?></span><?php endif; ?></p>
                        </div>
                        <div class="sh-actions">
                            <?php echo ae_retry_form($viewed, $here); ?>
                            <a class="st-btn st-btn-sm st-btn-ghost" href="<?php echo store_e(ae_url(['view' => 0])); ?>"><i class="fas fa-xmark"></i> Close preview</a>
                        </div>
                    </div>
                    <?php /* sandbox="" = no scripts, no forms, no top navigation, own origin: the stored HTML can't touch this page */ ?>
                    <iframe class="ae-frame" sandbox="" referrerpolicy="no-referrer" title="Preview of email #<?php echo (int) $viewed['id']; ?>"
                            srcdoc="<?php echo htmlspecialchars((string) $viewed['html'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>"></iframe>
                    <details style="margin-top:.75rem">
                        <summary class="sh-muted" style="cursor:pointer;font-weight:600">Plain-text version</summary>
                        <pre class="ae-text"><?php echo store_e($viewed['text']); ?></pre>
                    </details>
                </section>
            <?php elseif ($view_id > 0 && !$load_error): ?>
                <div class="st-alert st-alert-error" role="alert"><i class="fas fa-circle-exclamation"></i><span>Email #<?php echo $view_id; ?> was not found.</span></div>
            <?php endif; ?>

            <div class="so-toolbar">
                <nav class="od-tabs" aria-label="Email status">
                    <?php foreach ($statuses as $key => $label): ?>
                        <a href="<?php echo store_e(ae_url(['status' => $key, 'page' => 1])); ?>" class="<?php echo $status === $key ? 'active' : ''; ?>"<?php echo $status === $key ? ' aria-current="page"' : ''; ?>><?php echo store_e($label); ?><?php if ($key !== 'all' && !empty($counts[$key])): ?> (<?php echo (int) $counts[$key]; ?>)<?php endif; ?></a>
                    <?php endforeach; ?>
                </nav>
                <form class="so-search ad-filter" method="GET" action="admin-emails.php" role="search">
                    <?php if ($status !== 'all'): ?><input type="hidden" name="status" value="<?php echo store_e($status); ?>"><?php endif; ?>
                    <label class="st-sr" for="aeTemplate">Type of email</label>
                    <select id="aeTemplate" name="template" class="st-select">
                        <option value="">All types</option>
                        <?php foreach ($templates as $key => $label): ?>
                            <option value="<?php echo store_e($key); ?>"<?php echo $template === $key ? ' selected' : ''; ?>><?php echo store_e($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <label class="st-sr" for="aeQ">Recipient</label>
                    <input type="search" id="aeQ" name="q" class="st-input" placeholder="Recipient name or email" value="<?php echo store_e($q); ?>">
                    <button type="submit" class="st-btn st-btn-outline" aria-label="Filter"><i class="fas fa-magnifying-glass"></i></button>
                </form>
            </div>

            <?php if (!$rows && !$load_error): ?>
                <div class="st-empty">
                    <i class="fas fa-envelope-open"></i>
                    <h2>No emails here yet</h2>
                    <p>Emails appear here when people register, place orders or when order and store statuses change.</p>
                </div>
            <?php elseif ($rows): ?>
                <p class="sh-muted ad-count"><?php echo $total; ?> email<?php echo $total === 1 ? '' : 's'; ?> &middot; newest first</p>
                <div class="st-card ae-scroll">
                    <table class="st-table ae-table">
                        <thead>
                            <tr><th>When</th><th>To</th><th>Email</th><th>Status</th><th><span class="st-sr">Actions</span></th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($rows as $r): ?>
                                <tr class="<?php echo (int) $r['id'] === $view_id ? 'is-viewed' : ''; ?>">
                                    <td style="white-space:nowrap"><time datetime="<?php echo store_e(date('c', strtotime($r['created_at']))); ?>" title="<?php echo store_e(date('j M Y, g:i:s A', strtotime($r['created_at']))); ?>"><?php echo store_e(admin_time_ago($r['created_at'])); ?></time></td>
                                    <td class="ae-to">
                                        <strong><?php echo store_e($r['to_name'] !== '' ? $r['to_name'] : $r['to_email']); ?></strong>
                                        <?php if ($r['to_name'] !== ''): ?><span><?php echo store_e($r['to_email']); ?></span><?php endif; ?>
                                    </td>
                                    <td class="ae-sub">
                                        <a href="<?php echo store_e(ae_url(['view' => (int) $r['id']])); ?>#preview"><?php echo store_e($r['subject']); ?></a>
                                        <small><?php echo store_e($templates[$r['template']] ?? $r['template']); ?><?php $link = ae_related_link($r); echo $link !== '' ? ' &middot; ' . $link : ''; ?></small>
                                    </td>
                                    <td>
                                        <?php echo ae_status_pill($r['status']); ?>
                                        <?php if ($r['error'] !== ''): ?><span class="ae-err"><?php echo store_e($r['error']); ?></span><?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="sh-actions" style="justify-content:flex-end">
                                            <a class="st-btn st-btn-sm st-btn-ghost" href="<?php echo store_e(ae_url(['view' => (int) $r['id']])); ?>#preview"><i class="fas fa-eye"></i> Preview</a>
                                            <?php echo ae_retry_form($r, $here); ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <?php if ($pages > 1): ?>
                    <nav class="st-pager" aria-label="Pages">
                        <?php if ($page > 1): ?><a href="<?php echo store_e(ae_url(['page' => $page - 1])); ?>" rel="prev"><i class="fas fa-chevron-left"></i> Newer</a><?php endif; ?>
                        <span>Page <?php echo $page; ?> of <?php echo $pages; ?></span>
                        <?php if ($page < $pages): ?><a href="<?php echo store_e(ae_url(['page' => $page + 1])); ?>" rel="next">Older <i class="fas fa-chevron-right"></i></a><?php endif; ?>
                    </nav>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </main>

    <?php include 'includes/footer.php'; ?>
</body>
</html>
