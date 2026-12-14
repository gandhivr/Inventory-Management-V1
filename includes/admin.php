<?php
/**
 * Admin helpers
 * -------------
 * Shared by the admin dashboard, the seller approval page, the activity log and product moderation.
 * Every change here is written to the activity log in the same database transaction.
 */
require_once __DIR__ . '/store.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/activity.php';

/** Start the session and send anyone who is not an admin to the login page. Returns the admin's user id. */
function admin_require_login()
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    if (empty($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'admin') {
        header('Location: login.php');
        exit();
    }
    return (int) $_SESSION['user_id'];
}

/** CSS/JS for the admin pages (they share the seller design: tables, pills, chart). */
function admin_head_assets()
{
    echo '<link rel="stylesheet" href="css/store-seller.css?v=3">' . "\n";
    echo '<link rel="stylesheet" href="css/store-admin.css?v=1">' . "\n";
    echo '<script src="js/store-seller.js?v=1" defer></script>' . "\n";
}

/** Where admin forms may send the admin back to (only our own admin pages). */
function admin_safe_return($url, $fallback)
{
    $url = is_string($url) ? trim($url) : '';
    if ($url !== '' && preg_match('/^(admin-dashboard|admin-sellers|admin-activity|manage-products)\.php(\?[A-Za-z0-9_\-.%=&+]*)?$/', $url)) {
        return $url;
    }
    return $fallback;
}

/** Store approval states with label and pill style. */
function admin_approval_states()
{
    return [
        'pending'  => ['label' => 'Waiting for review', 'pill' => 'low'],
        'approved' => ['label' => 'Approved',           'pill' => 'in'],
        'rejected' => ['label' => 'Rejected',           'pill' => 'out'],
    ];
}

/** Number of active sellers whose store is waiting for review. */
function admin_pending_seller_count(PDO $pdo)
{
    try {
        return (int) $pdo->query("SELECT COUNT(*) FROM supplier_profile sp JOIN users u ON u.id = sp.user_id
                                  WHERE sp.approval_status = 'pending' AND u.role = 'supplier' AND u.status = 'active'")->fetchColumn();
    } catch (PDOException $e) {
        return 0;
    }
}

/**
 * Approve, reject or reset a seller's store.
 * $decision: approve | reject | pending. A rejection needs a reason (the seller sees it).
 * Returns [bool ok, string message].
 */
function admin_review_seller(PDO $pdo, $seller_id, $decision, $note)
{
    $map = ['approve' => 'approved', 'reject' => 'rejected', 'pending' => 'pending'];
    if (!isset($map[$decision])) {
        return [false, 'Unknown action.'];
    }
    $new = $map[$decision];
    $note = trim(preg_replace('/\s+/u', ' ', (string) $note));
    if (mb_strlen($note) > 255) {
        return [false, 'Please keep the note under 255 characters.'];
    }
    if ($new === 'rejected' && $note === '') {
        return [false, 'Please give a reason for the rejection. The seller will see it.'];
    }

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("SELECT u.id, u.username, sp.id AS profile_id, sp.approval_status,
                                      COALESCE(NULLIF(sp.company_name, ''), u.username) AS store_name
                               FROM users u JOIN supplier_profile sp ON sp.user_id = u.id
                               WHERE u.id = ? AND u.role = 'supplier'
                               ORDER BY sp.id DESC LIMIT 1 FOR UPDATE");
        $stmt->execute([(int) $seller_id]);
        $seller = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$seller) {
            $pdo->rollBack();
            return [false, 'That seller was not found.'];
        }
        if ($seller['approval_status'] === $new) {
            $pdo->rollBack();
            return [true, $seller['store_name'] . ' is already ' . strtolower(admin_approval_states()[$new]['label']) . '.'];
        }

        $pdo->prepare('UPDATE supplier_profile SET approval_status = ?, reviewed_at = NOW(), reviewed_by = ?, review_note = ? WHERE id = ?')
            ->execute([$new, (int) $_SESSION['user_id'], $note, (int) $seller['profile_id']]);

        $details = $seller['store_name'] . ' (' . $seller['username'] . ')' . ($note !== '' ? ': ' . $note : '');
        activity_log($pdo, 'seller.' . $decision, 'user', (int) $seller['id'], $details);
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('admin_review_seller failed: ' . $e->getMessage());
        return [false, 'Could not save the decision. Please try again.'];
    }

    // The decision is saved: tell the seller (approved / rejected with the reason). 'pending' sends nothing.
    if ($new !== 'pending') {
        require_once __DIR__ . '/mailer.php';
        mailer_send_seller_review($pdo, (int) $seller['id'], $new, $note);
    }

    $messages = [
        'approved' => $seller['store_name'] . ' is approved. Its products are now in the shop.',
        'rejected' => $seller['store_name'] . ' was rejected. Its products stay out of the shop.',
        'pending'  => $seller['store_name'] . ' is waiting for review again. Its products are out of the shop until approved.',
    ];
    return [true, $messages[$new]];
}

/**
 * Hide a product from the shop (with a reason the seller sees) or show it again.
 * Returns [bool ok, string message].
 */
function admin_set_product_hidden(PDO $pdo, $product_id, $hide, $reason)
{
    $reason = trim(preg_replace('/\s+/u', ' ', (string) $reason));
    if ($hide && $reason === '') {
        return [false, 'Please give a reason for hiding the product. The seller will see it.'];
    }
    if (mb_strlen($reason) > 255) {
        return [false, 'Please keep the reason under 255 characters.'];
    }

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT p.id, p.name, p.is_hidden, COALESCE(p.is_deleted, 0) AS is_deleted, u.username
                               FROM products p JOIN users u ON u.id = p.supplier_id WHERE p.id = ? FOR UPDATE');
        $stmt->execute([(int) $product_id]);
        $p = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$p) {
            $pdo->rollBack();
            return [false, 'That product was not found.'];
        }
        if ((int) $p['is_hidden'] === ($hide ? 1 : 0)) {
            $pdo->rollBack();
            return [true, $p['name'] . ($hide ? ' is already hidden.' : ' is already visible.')];
        }

        if ($hide) {
            $pdo->prepare('UPDATE products SET is_hidden = 1, hidden_reason = ?, hidden_at = NOW(), hidden_by = ? WHERE id = ?')
                ->execute([$reason, (int) $_SESSION['user_id'], (int) $p['id']]);
            activity_log($pdo, 'product.hide', 'product', (int) $p['id'], $p['name'] . ' (seller ' . $p['username'] . '): ' . $reason);
        } else {
            $pdo->prepare("UPDATE products SET is_hidden = 0, hidden_reason = '', hidden_at = NULL, hidden_by = NULL WHERE id = ?")
                ->execute([(int) $p['id']]);
            activity_log($pdo, 'product.unhide', 'product', (int) $p['id'], $p['name'] . ' (seller ' . $p['username'] . ')');
        }
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('admin_set_product_hidden failed: ' . $e->getMessage());
        return [false, 'Could not save the change. Please try again.'];
    }

    if ($hide) {
        return [true, $p['name'] . ' is hidden from the shop. The seller can see why.'];
    }
    return [true, $p['name'] . ' is back in the shop' . ((int) $p['is_deleted'] === 1 ? ' list (it is still deleted by the seller, so shoppers won\'t see it).' : '.')];
}

/** "3 min ago", "5 h ago", "2 days ago", or a date for older times. */
function admin_time_ago($datetime)
{
    $ts = strtotime((string) $datetime);
    if (!$ts) {
        return '';
    }
    $diff = time() - $ts;
    if ($diff < 60) {
        return 'just now';
    }
    if ($diff < 3600) {
        return floor($diff / 60) . ' min ago';
    }
    if ($diff < 86400) {
        return floor($diff / 3600) . ' h ago';
    }
    if ($diff < 7 * 86400) {
        $d = (int) floor($diff / 86400);
        return $d . ($d === 1 ? ' day ago' : ' days ago');
    }
    return date('j M Y', $ts);
}
