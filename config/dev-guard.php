<?php
/**
 * Developer Page Guard
 *
 * Debug, test and setup pages must not be open to every visitor on the live site.
 * Include this file at the very top of such a page (before any output) and call:
 *
 *   require_admin_dev_access();   // debug / email test pages: logged-in admins only
 *   require_setup_access(...);    // setup pages: fresh install (no admin yet) OR logged-in admins
 *
 * This file only defines functions, so including it prints nothing.
 */

/**
 * Allow the request only for a logged-in admin, otherwise stop with HTTP 403.
 *
 * We do NOT trust $_SERVER['REMOTE_ADDR'] (the "localhost only" trick) here,
 * because behind a hosting proxy every visitor can appear to come from 127.0.0.1.
 */
function require_admin_dev_access() {
    // Start the session only if the page has not started one yet
    // (calling session_start() twice prints a "session already active" notice)
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }

    if (dev_guard_is_admin_session()) {
        return; // Logged-in admin - let the page run
    }

    dev_guard_deny('Access denied: this developer page is only for logged-in admins.');
}

/**
 * Guard for setup.php and setup-admin.php.
 *
 * Allows the request when:
 *   1. a logged-in admin is visiting, or
 *   2. this is a fresh install: the database or the users table does not exist yet,
 *      or there are zero users with role 'admin'.
 * Once an admin account exists, everybody else gets HTTP 403.
 *
 * $db = ['host' => ..., 'username' => ..., 'password' => ..., 'dbname' => ...]
 * If $db is not given, the settings are read from config/database.php.
 */
function require_setup_access($db = null) {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }

    if (dev_guard_is_admin_session()) {
        return; // Logged-in admin - always allowed
    }

    if ($db === null) {
        $db = dev_guard_read_db_settings();
    }

    // true = an admin exists, false = fresh install, null = could not check
    $admin_exists = ($db === null) ? null : dev_guard_admin_exists($db);

    if ($admin_exists === false) {
        return; // Fresh install - nobody can log in as admin yet, so setup must be reachable
    }

    if ($admin_exists === true) {
        dev_guard_deny('Access denied: an admin account already exists, so this setup page is only for logged-in admins.');
    }

    // We could not reach the database to check. Fail closed (deny) instead of opening
    // the setup page to everyone, and do not show the database error details.
    dev_guard_deny('Access denied: could not confirm that this is a fresh install, so this setup page is only for logged-in admins.');
}

/**
 * True when the current session belongs to a logged-in admin
 * (same check the admin pages use: user_id is set and role is 'admin').
 */
function dev_guard_is_admin_session() {
    return isset($_SESSION['user_id'], $_SESSION['role']) && $_SESSION['role'] === 'admin';
}

/**
 * Send HTTP 403 with a short plain-text message and stop the script.
 */
function dev_guard_deny($message) {
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
    }
    echo $message;
    exit();
}

/**
 * Check whether at least one user with role 'admin' exists.
 *
 * We connect WITHOUT a database name first (like setup.php does), so a missing
 * database is a normal "fresh install" answer instead of a connection error.
 * config/database.php is NOT included here, because it calls die() and prints
 * the error text when the database is missing.
 *
 * Returns true (admin exists), false (fresh install) or null (could not check).
 */
function dev_guard_admin_exists($db) {
    try {
        $pdo = new PDO("mysql:host={$db['host']};charset=utf8", $db['username'], $db['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 5
        ]);

        // Does the database contain a users table? (No database = no table = fresh install)
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'users'");
        $stmt->execute([$db['dbname']]);
        if ((int)$stmt->fetchColumn() === 0) {
            return false;
        }

        // Count every admin row (blocked or soft-deleted admins count too, to stay on the safe side)
        $table = '`' . str_replace('`', '``', $db['dbname']) . '`.`users`';
        $count = (int)$pdo->query("SELECT COUNT(*) FROM $table WHERE role = 'admin'")->fetchColumn();
        return $count > 0;

    } catch (PDOException $e) {
        // Log the real reason for the developer, but never show it to the visitor
        error_log('dev-guard: setup admin check failed: ' . $e->getMessage());
        return null;
    }
}

/**
 * Read $host, $dbname, $username and $password from config/database.php
 * WITHOUT running that file (running it would die() when the database is missing).
 *
 * PHP's own tokenizer is used, so comments are skipped and only simple lines like
 *   $host = 'localhost';
 * are read. Returns null if any of the four settings cannot be read.
 */
function dev_guard_read_db_settings() {
    $code = @file_get_contents(__DIR__ . '/database.php');
    if ($code === false) {
        return null;
    }

    $wanted = ['$host' => 'host', '$dbname' => 'dbname', '$username' => 'username', '$password' => 'password'];

    // Keep only real code tokens (drop whitespace and comments)
    $tokens = [];
    foreach (token_get_all($code) as $token) {
        if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        $tokens[] = $token;
    }

    $settings = [];
    for ($i = 0; $i + 3 < count($tokens); $i++) {
        // Looking for:  $name  =  'text'  ;
        $var = $tokens[$i];
        $str = $tokens[$i + 2];
        if (is_array($var) && $var[0] === T_VARIABLE && isset($wanted[$var[1]])
            && !isset($settings[$wanted[$var[1]]])
            && $tokens[$i + 1] === '='
            && is_array($str) && $str[0] === T_CONSTANT_ENCAPSED_STRING
            && $tokens[$i + 3] === ';') {
            $value = dev_guard_string_value($str[1]);
            if ($value === null) {
                return null;
            }
            $settings[$wanted[$var[1]]] = $value;
        }
    }

    return count($settings) === 4 ? $settings : null;
}

/**
 * Turn a PHP string literal such as 'abc' into its text value.
 * Double-quoted strings are accepted only when they contain no $variables or \escapes.
 * Returns null for anything else.
 */
function dev_guard_string_value($literal) {
    $quote = substr($literal, 0, 1);
    $inner = substr($literal, 1, -1);

    if ($quote === "'") {
        // Inside single quotes PHP only understands \\ and \'
        return strtr($inner, ['\\\\' => '\\', "\\'" => "'"]);
    }

    if ($quote === '"' && strpbrk($inner, '$\\') === false) {
        return $inner;
    }

    return null;
}
