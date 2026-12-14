<?php
/**
 * Protection against forged form posts (CSRF)
 * -------------------------------------------
 * Another website could otherwise make a signed-in buyer's browser post to our pages
 * (for example "cancel order 12") without the buyer knowing.
 *
 * Every form that changes something prints csrf_field(); the page that receives the form calls
 * csrf_valid() first. The token is random, kept in the session and never shown to other sites,
 * so a forged post can't include it.
 */

/** The session's token (created the first time it is needed). */
function csrf_token()
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/** Hidden <input> to put inside a <form method="POST">. */
function csrf_field()
{
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '">';
}

/** True when the posted token (form field or X-CSRF-Token header) matches the session's token. */
function csrf_valid()
{
    $sent = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    $known = $_SESSION['csrf_token'] ?? '';
    return is_string($sent) && is_string($known) && $known !== '' && hash_equals($known, $sent);
}
