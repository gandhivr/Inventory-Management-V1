<?php
/**
 * Activity log
 * ------------
 * One line per important action: who did it, what, to which record, when and from which IP.
 * Shown to admins on admin-activity.php.
 *
 *   activity_log($pdo, 'seller.approve', 'user', 26, 'Approved TechHub Electronics');
 *
 * The person doing it is taken from the session (or $actor for sign-ins).
 * Logging never breaks the action that called it: a database error only goes to the PHP error log.
 * When called inside a transaction, the line is saved or rolled back together with the action.
 */

/** Every action the site logs, with a readable label and a Font Awesome icon. */
function activity_actions()
{
    return [
        'seller.approve'     => ['Store approved', 'fa-circle-check'],
        'seller.reject'      => ['Store rejected', 'fa-circle-xmark'],
        'seller.pending'     => ['Store set back to pending', 'fa-hourglass-half'],
        'product.hide'       => ['Product hidden', 'fa-eye-slash'],
        'product.unhide'     => ['Product shown again', 'fa-eye'],
        'product.delete'     => ['Product deleted', 'fa-trash'],
        'order.status'       => ['Order status changed', 'fa-truck-fast'],
        'order.edit'         => ['Order edited', 'fa-pen'],
        'order.delete'       => ['Order deleted', 'fa-trash'],
        'user.register'      => ['Account created', 'fa-user-plus'],
        'user.create'        => ['User added by admin', 'fa-user-plus'],
        'user.update'        => ['User details changed', 'fa-user-pen'],
        'user.deactivate'    => ['User deactivated', 'fa-user-slash'],
        'user.restore'       => ['User restored', 'fa-user-check'],
        'user.delete'        => ['User deleted', 'fa-user-xmark'],
        'auth.admin_login'   => ['Admin signed in', 'fa-right-to-bracket'],
        'auth.login_failed'  => ['Failed sign-in', 'fa-triangle-exclamation'],
    ];
}

/** Readable label for an action key (falls back to the key itself). */
function activity_label($action)
{
    $all = activity_actions();
    return $all[$action][0] ?? (string) $action;
}

/** Font Awesome icon class for an action key. */
function activity_icon($action)
{
    $all = activity_actions();
    return $all[$action][1] ?? 'fa-circle-info';
}

/**
 * Save one activity line.
 * $actor: optional ['id' => ..., 'name' => ..., 'role' => ...] when the session doesn't know the person yet
 * (for example a failed sign-in).
 */
function activity_log(PDO $pdo, $action, $target_type = '', $target_id = null, $details = '', ?array $actor = null)
{
    if ($actor !== null) {
        // Given explicitly (a sign-in attempt): never fall back to whoever the session belongs to
        $actor_id = $actor['id'] ?? null;
        $actor_name = $actor['name'] ?? '';
        $actor_role = $actor['role'] ?? '';
    } else {
        $actor_id = $_SESSION['user_id'] ?? null;
        $actor_name = $_SESSION['username'] ?? '';
        $actor_role = $_SESSION['role'] ?? '';
    }
    $ip = isset($_SERVER['REMOTE_ADDR']) ? substr((string) $_SERVER['REMOTE_ADDR'], 0, 45) : '';

    try {
        $stmt = $pdo->prepare('INSERT INTO activity_log (actor_id, actor_name, actor_role, action, target_type, target_id, details, ip)
                               VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([
            $actor_id !== null ? (int) $actor_id : null,
            mb_substr((string) $actor_name, 0, 100),
            mb_substr((string) $actor_role, 0, 20),
            mb_substr((string) $action, 0, 50),
            mb_substr((string) $target_type, 0, 30),
            $target_id !== null ? (int) $target_id : null,
            mb_substr((string) $details, 0, 500),
            $ip,
        ]);
    } catch (PDOException $e) {
        error_log('activity_log failed (' . $action . '): ' . $e->getMessage());
    }
}
