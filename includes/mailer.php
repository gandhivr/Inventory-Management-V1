<?php
/**
 * Transactional email (one place for all mail)
 * ============================================
 * Welcome emails, order confirmations, seller order notices, order status updates and
 * seller approval emails. Sent over SMTP (Gmail SMTP with an App Password on the live site).
 *
 * How it works
 *  1. A page calls one of the mailer_send_*() functions AFTER its database transaction committed.
 *  2. The email is rendered (HTML + plain text) and saved in the email_log table as 'queued'.
 *  3. When the page has finished (register_shutdown_function), the response is sent to the browser
 *     first (fastcgi_finish_request / litespeed_finish_request when available) and only then the
 *     queued emails go out over SMTP. So email never slows down or breaks a page.
 *  4. Every result is stored in email_log: sent, failed (+ short error) or logged.
 *     With the 'log' driver nothing leaves the computer: the email is only saved (status 'logged').
 *     Admins see all of this on admin-emails.php (preview, retry, test email).
 *
 * Settings (environment variables first, then config/mail-secrets.php, then the defaults):
 *   MAIL_DRIVER      smtp | log   (default: smtp when SMTP_PASSWORD is set, otherwise log)
 *   SMTP_HOST        default smtp.gmail.com
 *   SMTP_PORT        default 587 (465 when SMTP_ENCRYPTION is ssl)
 *   SMTP_ENCRYPTION  tls (STARTTLS, port 587) | ssl (TLS from the start, port 465)
 *                    | none (ONLY for a test server on this computer, refused for any other host)
 *   SMTP_USERNAME, SMTP_PASSWORD   e.g. your Gmail address and a Gmail App Password
 *   MAIL_FROM        sender address (default: SMTP_USERNAME)
 *   MAIL_FROM_NAME   default ProStock
 *   APP_URL          base URL for links in emails, e.g. https://yourshop.example.com
 *                    (default: worked out from the current request)
 * Passwords are never printed or written to a log.
 */
require_once __DIR__ . '/store.php';  // store_money(), store_image(), store_e()
require_once __DIR__ . '/orders.php'; // order_status_info(), order_timeline()

if (!defined('MAILER_BRAND')) {
    define('MAILER_BRAND', '#2563eb');
    define('MAILER_FONT', "-apple-system,'Segoe UI',Roboto,Helvetica,Arial,sans-serif");
}

/* =====================================================================
 * 1. Settings
 * ===================================================================== */

/**
 * The mail settings, checked and with defaults filled in.
 * Extra keys: 'source' (key => env|file|default), 'problems' (list of warnings for the admin page),
 * 'password_set' (bool). Pass $fresh = true to read the settings again.
 */
function mailer_config($fresh = false)
{
    static $cfg = null;
    if ($cfg !== null && !$fresh) {
        return $cfg;
    }

    $file = [];
    $path = __DIR__ . '/../config/mail-secrets.php';
    if (is_file($path)) {
        try {
            $loaded = include $path;
            if (is_array($loaded)) {
                $file = $loaded;
            }
        } catch (Throwable $e) {
            error_log('mailer: config/mail-secrets.php could not be read');
        }
    }

    $source = [];
    $get = function ($key) use ($file, &$source) {
        $v = getenv($key);
        if (($v === false || $v === '') && isset($_SERVER[$key]) && is_scalar($_SERVER[$key])) {
            $v = (string) $_SERVER[$key];
        }
        if ($v !== false && $v !== '') {
            $source[$key] = 'env';
            return trim((string) $v);
        }
        if (isset($file[$key]) && is_scalar($file[$key]) && trim((string) $file[$key]) !== '') {
            $source[$key] = 'file';
            return trim((string) $file[$key]);
        }
        $source[$key] = 'default';
        return '';
    };

    $problems = [];
    $host = strtolower($get('SMTP_HOST')) ?: 'smtp.gmail.com';
    if (!preg_match('/^[a-z0-9.\-]+$|^\[?[0-9a-f:.]+\]?$/', $host)) {
        $problems[] = 'SMTP_HOST is not a valid host name.';
        $host = 'smtp.gmail.com';
    }

    $password = $get('SMTP_PASSWORD');
    if (stripos($password, 'PUT-YOUR') === 0) {
        $problems[] = 'SMTP_PASSWORD still has the placeholder from the example file.';
        $password = '';
    }
    if ($password !== '' && strpos($host, 'gmail.com') !== false) {
        $password = str_replace(' ', '', $password); // Google shows App Passwords as "abcd efgh ijkl mnop"
    }
    $username = $get('SMTP_USERNAME');

    $enc = strtolower($get('SMTP_ENCRYPTION'));
    $port_raw = $get('SMTP_PORT');
    if ($enc === 'starttls') {
        $enc = 'tls';
    }
    if ($enc === '') {
        $enc = ((int) $port_raw === 465) ? 'ssl' : 'tls';
    }
    if (!in_array($enc, ['tls', 'ssl', 'none'], true)) {
        $problems[] = 'SMTP_ENCRYPTION must be tls, ssl or none. Using tls.';
        $enc = 'tls';
    }
    $port = (int) $port_raw;
    if ($port < 1 || $port > 65535) {
        if ($port_raw !== '') {
            $problems[] = 'SMTP_PORT is not a valid port number.';
        }
        $port = ($enc === 'ssl') ? 465 : 587;
    }

    $driver = strtolower($get('MAIL_DRIVER'));
    if ($driver === '') {
        $driver = ($password !== '') ? 'smtp' : 'log';
    } elseif (!in_array($driver, ['smtp', 'log'], true)) {
        $problems[] = 'MAIL_DRIVER must be smtp or log. Using log.';
        $driver = 'log';
    }

    $from = $get('MAIL_FROM');
    if ($from !== '' && !mailer_valid_email($from)) {
        $problems[] = 'MAIL_FROM is not a valid email address.';
        $from = '';
    }
    if ($from === '' && mailer_valid_email($username)) {
        $from = $username;
    }
    if ($from === '') {
        $from = 'no-reply@prostock.local';
        if ($driver === 'smtp') {
            $problems[] = 'Set MAIL_FROM (or use an email address as SMTP_USERNAME).';
        }
    }
    $from_name = mailer_clean_header($get('MAIL_FROM_NAME')) ?: 'ProStock';

    $app_url = rtrim($get('APP_URL'), '/');
    if ($app_url !== '' && !preg_match('#^https?://[A-Za-z0-9.\-]+(:\d+)?(/[A-Za-z0-9._~\-/%]*)?$#', $app_url)) {
        $problems[] = 'APP_URL must look like https://example.com or https://example.com/shop.';
        $app_url = '';
    }
    if ($app_url === '') {
        $app_url = mailer_guess_app_url();
    }

    if ($driver === 'smtp') {
        if ($password === '' && $username !== '') {
            $problems[] = 'SMTP_USERNAME is set but SMTP_PASSWORD is empty.';
        }
        if ($enc === 'none' && !mailer_is_loopback($host)) {
            $problems[] = 'SMTP_ENCRYPTION=none is only allowed for a test server on this computer. Emails will fail.';
        }
    }

    $cfg = [
        'driver' => $driver,
        'host' => $host,
        'port' => $port,
        'encryption' => $enc,
        'username' => $username,
        'password' => $password,
        'password_set' => ($password !== ''),
        'from' => $from,
        'from_name' => $from_name,
        'app_url' => $app_url,
        'source' => $source,
        'problems' => $problems,
    ];
    return $cfg;
}

/** Base URL of the shop from the current request, e.g. http://localhost/Inventory-Management-V1 */
function mailer_guess_app_url()
{
    $host = isset($_SERVER['HTTP_HOST']) && is_string($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '';
    if ($host === '' || !preg_match('/^[A-Za-z0-9.\-]+(:\d{1,5})?$|^\[[0-9a-fA-F:.]+\](:\d{1,5})?$/', $host)) {
        $host = 'localhost';
    }
    $https = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string) $_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https');
    // Every page that sends mail lives in the shop's top folder, so the folder of the script is the shop's folder
    $dir = (PHP_SAPI === 'cli') ? '' : str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/')));
    $dir = rtrim($dir, '/.');
    $dir = preg_replace('#[^A-Za-z0-9._~\-/]#', '', $dir);
    return ($https ? 'https' : 'http') . '://' . $host . $dir;
}

function mailer_is_loopback($host)
{
    return in_array(trim(strtolower((string) $host), '[]'), ['127.0.0.1', 'localhost', '::1'], true);
}

/** True for a normal, single email address (no line breaks, max 254 characters). */
function mailer_valid_email($email)
{
    $email = (string) $email;
    return $email !== '' && strlen($email) <= 254 && !preg_match('/[\r\n\0<>",;]/', $email)
        && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}

/** A header value with line breaks and control characters removed (stops header injection). */
function mailer_clean_header($value)
{
    return trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string) $value));
}

/** Absolute link to a page of the shop, e.g. mailer_url('order-details.php?id=5'). */
function mailer_url($path)
{
    return mailer_config()['app_url'] . '/' . ltrim((string) $path, '/');
}

/** Absolute URL of a file inside the shop folder (each part of the path URL-encoded). */
function mailer_file_url($relative)
{
    $parts = array_map('rawurlencode', explode('/', str_replace('\\', '/', ltrim((string) $relative, '/'))));
    return mailer_config()['app_url'] . '/' . implode('/', $parts);
}

/* =====================================================================
 * 2. Queue and delivery
 * ===================================================================== */

final class MailerQueue
{
    /** @var array[] emails waiting for the end of the request */
    public static $items = [];
    /** @var PDO|null */
    public static $pdo = null;
    public static $registered = false;
}

/**
 * Save an email in email_log and send it when the page has finished.
 * Never throws. Returns the email_log id (or null when it could not be saved).
 */
function mailer_queue(PDO $pdo, $to_email, $to_name, $subject, $template, $html, $text, $related_type = '', $related_id = null)
{
    try {
        $cfg = mailer_config();
        $to_email = trim((string) $to_email);
        $to_name = mb_substr(mailer_clean_header($to_name), 0, 100);
        $subject = mb_substr(mailer_clean_header($subject), 0, 200);
        $valid = mailer_valid_email($to_email);

        if (!$valid) {
            $status = 'failed';
            $error = 'Invalid recipient address';
        } elseif ($cfg['driver'] === 'log') {
            $status = 'logged';
            $error = '';
        } else {
            $status = 'queued';
            $error = '';
        }

        $id = null;
        try {
            $stmt = $pdo->prepare('INSERT INTO email_log (to_email, to_name, subject, template, related_type, related_id, html, text, status, error)
                                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $stmt->execute([
                mb_substr($to_email, 0, 254), $to_name, $subject, mb_substr((string) $template, 0, 40),
                mb_substr((string) $related_type, 0, 20), $related_id !== null ? (int) $related_id : null,
                (string) $html, (string) $text, $status, $error,
            ]);
            $id = (int) $pdo->lastInsertId();
        } catch (PDOException $e) {
            // email_log missing (database/phase5-email.sql not run yet): still send the email
            error_log('mailer: could not save to email_log (' . $template . '): ' . $e->getMessage());
        }

        if ($status === 'failed') {
            error_log('mailer: ' . $template . ' email not sent: invalid recipient address');
        }
        if ($status === 'queued') {
            MailerQueue::$items[] = ['id' => $id, 'to_email' => $to_email, 'to_name' => $to_name, 'subject' => $subject,
                                     'html' => (string) $html, 'text' => (string) $text, 'template' => (string) $template];
            MailerQueue::$pdo = $pdo;
            if (!MailerQueue::$registered) {
                MailerQueue::$registered = true;
                register_shutdown_function('mailer_flush');
            }
        }
        return $id;
    } catch (Throwable $e) {
        error_log('mailer_queue failed (' . $template . '): ' . $e->getMessage());
        return null;
    }
}

/** Shutdown handler: finish the response for the browser, then send the queued emails. */
function mailer_flush()
{
    $items = MailerQueue::$items;
    MailerQueue::$items = [];
    if (!$items) {
        return;
    }
    try {
        ignore_user_abort(true);
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close(); // the buyer's next page must not wait for our session lock
        }
        mailer_finish_response();
        @set_time_limit(120);
        mailer_deliver(MailerQueue::$pdo, $items);
    } catch (Throwable $e) {
        error_log('mailer_flush failed: ' . $e->getMessage());
    }
}

/** Let the browser have the full response now, so it doesn't wait while emails are sent. */
function mailer_finish_response()
{
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
        return;
    }
    if (function_exists('litespeed_finish_request')) {
        litespeed_finish_request();
        return;
    }
    if (PHP_SAPI === 'cli') {
        return;
    }
    // Apache mod_php (XAMPP): send a Content-Length so the browser knows the response is complete
    if (!headers_sent() && !ini_get('zlib.output_compression')) {
        $out = '';
        while (ob_get_level() > 0) {
            $chunk = @ob_get_clean();
            if ($chunk === false) {
                break;
            }
            $out = $chunk . $out;
        }
        header('Connection: close');
        header('Content-Length: ' . strlen($out));
        echo $out;
    }
    @flush();
}

/**
 * Send emails now and store each result in email_log.
 * $items: [['id', 'to_email', 'to_name', 'subject', 'html', 'text'], ...]
 * Returns id/index => ['ok' => bool, 'status' => sent|failed|logged, 'error' => string].
 */
function mailer_deliver(?PDO $pdo, array $items)
{
    $cfg = mailer_config();
    $results = [];

    if ($cfg['driver'] === 'log') {
        foreach ($items as $k => $item) {
            mailer_mark($pdo, $item['id'] ?? null, 'logged', '');
            $results[$k] = ['ok' => true, 'status' => 'logged', 'error' => ''];
        }
        return $results;
    }

    $setup_error = '';
    if ($cfg['encryption'] === 'none' && !mailer_is_loopback($cfg['host'])) {
        $setup_error = 'SMTP_ENCRYPTION=none is only allowed for a local test server';
    } elseif (!mailer_valid_email($cfg['from'])) {
        $setup_error = 'MAIL_FROM is not set';
    }

    $smtp = null;
    foreach ($items as $k => $item) {
        if ($setup_error !== '') {
            $results[$k] = ['ok' => false, 'status' => 'failed', 'error' => $setup_error];
            mailer_mark($pdo, $item['id'] ?? null, 'failed', $setup_error);
            continue;
        }
        if (!mailer_valid_email($item['to_email'] ?? '')) {
            $results[$k] = ['ok' => false, 'status' => 'failed', 'error' => 'Invalid recipient address'];
            mailer_mark($pdo, $item['id'] ?? null, 'failed', 'Invalid recipient address');
            continue;
        }
        $stage = 'connect';
        try {
            if ($smtp === null) {
                $smtp = new MailerSmtp($cfg);
                $smtp->open();
            }
            $stage = 'send';
            $raw = mailer_build_message($cfg, $item['to_email'], $item['to_name'] ?? '', $item['subject'] ?? '', $item['html'] ?? '', $item['text'] ?? '');
            $smtp->send($cfg['from'], $item['to_email'], $raw);
            $results[$k] = ['ok' => true, 'status' => 'sent', 'error' => ''];
            mailer_mark($pdo, $item['id'] ?? null, 'sent', '');
        } catch (Throwable $e) {
            $error = mb_substr(mailer_clean_header($e->getMessage()), 0, 250);
            $results[$k] = ['ok' => false, 'status' => 'failed', 'error' => $error];
            mailer_mark($pdo, $item['id'] ?? null, 'failed', $error);
            error_log('mailer: email #' . ($item['id'] ?? '-') . ' (' . ($item['template'] ?? '') . ') failed: ' . $error);
            if ($smtp !== null) {
                $smtp->close();
                $smtp = null;
            }
            if ($stage === 'connect') {
                $setup_error = $error; // the server can't be reached or refused the login: don't try again for each email
            }
        }
    }
    if ($smtp !== null) {
        $smtp->quit();
    }
    return $results;
}

/** Store the result of one email in email_log (never throws). */
function mailer_mark(?PDO $pdo, $id, $status, $error)
{
    if (!$pdo || !$id) {
        return;
    }
    try {
        $pdo->prepare("UPDATE email_log SET status = ?, error = ?, attempts = attempts + ?,
                              sent_at = CASE WHEN ? = 'sent' THEN NOW() ELSE sent_at END
                       WHERE id = ?")
            ->execute([$status, mb_substr((string) $error, 0, 255), $status === 'logged' ? 0 : 1, $status, (int) $id]);
    } catch (Throwable $e) {
        error_log('mailer_mark failed: ' . $e->getMessage());
    }
}

/**
 * Send one email_log row again right now (admin "Retry"). Only failed rows, or rows stuck in
 * 'queued' for more than 10 minutes. Returns [ok, message].
 */
function mailer_retry(PDO $pdo, $id)
{
    $stmt = $pdo->prepare("SELECT *, (created_at < NOW() - INTERVAL 10 MINUTE) AS is_old FROM email_log WHERE id = ?");
    $stmt->execute([(int) $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return [false, 'That email was not found.'];
    }
    if (!($row['status'] === 'failed' || ($row['status'] === 'queued' && (int) $row['is_old'] === 1))) {
        return [false, 'Only failed emails can be sent again.'];
    }
    // Claim the row first, so two clicks can't send it twice
    $claim = $pdo->prepare("UPDATE email_log SET status = 'queued', error = '' WHERE id = ? AND status = ?");
    $claim->execute([(int) $id, $row['status']]);
    if ($row['status'] !== 'queued' && $claim->rowCount() !== 1) {
        return [false, 'That email is already being sent.'];
    }
    $result = mailer_deliver($pdo, [['id' => (int) $row['id'], 'to_email' => $row['to_email'], 'to_name' => $row['to_name'],
                                     'subject' => $row['subject'], 'html' => $row['html'], 'text' => $row['text'], 'template' => $row['template']]]);
    $r = reset($result);
    if ($r['status'] === 'sent') {
        return [true, 'Email #' . (int) $id . ' was sent to ' . $row['to_email'] . '.'];
    }
    if ($r['status'] === 'logged') {
        return [true, 'Email #' . (int) $id . ' was saved to the log (MAIL_DRIVER is log, so nothing was sent).'];
    }
    return [false, 'Email #' . (int) $id . ' failed again: ' . $r['error']];
}

/** Send a test email now (admin page). Returns [ok, message]. */
function mailer_send_test(PDO $pdo, $to)
{
    $to = trim((string) $to);
    if (!mailer_valid_email($to)) {
        return [false, 'Please enter a valid email address.'];
    }
    $cfg = mailer_config();
    $when = date('j M Y, g:i:s A');
    $html = mailer_layout('This is a test email from ProStock.',
        mailer_h1('Test email', '&#x2709;&#xFE0F;')
        . mailer_p('Hi,')
        . mailer_p('This is a test email from your ProStock shop. If you can read it, email is working.')
        . mailer_box(mailer_kv([
            ['Sent at', store_e($when)],
            ['Driver', store_e($cfg['driver'])],
            ['Server', store_e($cfg['host'] . ':' . $cfg['port'] . ' (' . $cfg['encryption'] . ')')],
            ['Prices look like', store_e(store_money(1299) . ' and ' . store_money(249.5))],
        ]))
        . mailer_button(mailer_url('admin-emails.php'), 'Open the email log'));
    $text = "Hi,\n\nThis is a test email from your ProStock shop. If you can read it, email is working.\n\n"
        . "Sent at: $when\nDriver: {$cfg['driver']}\nServer: {$cfg['host']}:{$cfg['port']} ({$cfg['encryption']})\n"
        . 'Prices look like: ' . store_money(1299) . ' and ' . store_money(249.5) . "\n\n"
        . 'Email log: ' . mailer_url('admin-emails.php') . "\n" . mailer_text_footer();

    $saved_driver = $cfg['driver'];
    $subject = 'ProStock test email (' . $when . ')';
    // Saved as 'queued' (or 'logged'), then sent right away instead of at the end of the page
    $items_before = MailerQueue::$items;
    $id = mailer_queue($pdo, $to, '', $subject, 'test', $html, $text, '', null);
    MailerQueue::$items = $items_before; // not again at the end of the page
    if ($saved_driver === 'log') {
        return [true, 'MAIL_DRIVER is log: the test email was saved in the log below, but nothing was sent.'];
    }
    $result = mailer_deliver($pdo, [['id' => $id, 'to_email' => $to, 'to_name' => '', 'subject' => $subject,
                                     'html' => $html, 'text' => $text, 'template' => 'test']]);
    $r = reset($result);
    if ($r['ok']) {
        return [true, 'SMTP works: the test email was sent to ' . $to . '. Check the inbox (and the spam folder).'];
    }
    return [false, 'The test email failed: ' . $r['error']];
}

/* =====================================================================
 * 3. SMTP client (no external library)
 * ===================================================================== */

class MailerSmtpException extends RuntimeException
{
}

/**
 * A small SMTP client: EHLO, STARTTLS (TLS 1.2+, certificate checked), AUTH LOGIN/PLAIN,
 * MAIL FROM / RCPT TO / DATA, QUIT. Error messages never contain the password.
 */
class MailerSmtp
{
    private $cfg;
    private $sock = null;
    private $ext = [];

    public function __construct(array $cfg)
    {
        $this->cfg = $cfg;
    }

    /** Connect, say hello, switch on TLS and log in. */
    public function open()
    {
        $host = $this->cfg['host'];
        $port = (int) $this->cfg['port'];
        $enc = $this->cfg['encryption'];
        if ($enc === 'none' && !mailer_is_loopback($host)) {
            throw new MailerSmtpException('SMTP_ENCRYPTION=none is only allowed for a local test server');
        }

        $ssl = [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
            'peer_name' => $host,
            'SNI_enabled' => true,
            'disable_compression' => true,
            'crypto_method' => $this->cryptoMethod(),
        ];
        $cafile = ini_get('openssl.cafile') ?: ini_get('curl.cainfo');
        if ($cafile && is_file($cafile)) {
            $ssl['cafile'] = $cafile;
        }
        $context = stream_context_create(['ssl' => $ssl]);
        $target = ($enc === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;

        $errno = 0;
        $errstr = '';
        $sock = @stream_socket_client($target, $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $context);
        if (!$sock) {
            $why = trim((string) $errstr) !== '' ? $errstr : 'no answer';
            throw new MailerSmtpException('Could not connect to ' . $host . ':' . $port . ' (' . $why . ')');
        }
        $this->sock = $sock;
        stream_set_timeout($this->sock, 15);

        $greeting = $this->read();
        if ($greeting['code'] !== 220) {
            throw new MailerSmtpException('Server greeting: ' . $this->short($greeting));
        }
        $this->ehlo();

        if ($enc === 'tls') {
            if (!isset($this->ext['STARTTLS'])) {
                throw new MailerSmtpException('The server does not offer STARTTLS. Try SMTP_ENCRYPTION=ssl with port 465.');
            }
            $this->command('STARTTLS', [220]);
            $ok = @stream_socket_enable_crypto($this->sock, true, $this->cryptoMethod());
            if ($ok !== true) {
                $last = error_get_last();
                $detail = $last && stripos($last['message'], 'certificate') !== false ? ' (certificate could not be verified)' : '';
                throw new MailerSmtpException('TLS handshake with ' . $host . ' failed' . $detail);
            }
            $this->ehlo(); // the server's list of features can change after TLS
        }

        if ((string) $this->cfg['username'] !== '') {
            $this->login((string) $this->cfg['username'], (string) $this->cfg['password']);
        }
    }

    /** Send one complete message (headers + body, CRLF line endings). */
    public function send($from, $to, $raw)
    {
        $this->command('MAIL FROM:<' . $from . '>', [250]);
        $this->command('RCPT TO:<' . $to . '>', [250, 251]);
        $this->command('DATA', [354]);
        // Dot-stuffing: a line that starts with "." gets a second "." (RFC 5321 4.5.2)
        $data = preg_replace('/(?<=\n)\./', '..', $raw);
        if (substr($data, 0, 1) === '.') {
            $data = '.' . $data;
        }
        if (substr($data, -2) !== "\r\n") {
            $data .= "\r\n";
        }
        stream_set_timeout($this->sock, 60);
        $this->write($data . ".\r\n");
        $reply = $this->read();
        stream_set_timeout($this->sock, 15);
        if ($reply['code'] !== 250) {
            throw new MailerSmtpException('Message refused: ' . $this->short($reply));
        }
    }

    public function quit()
    {
        if ($this->sock) {
            try {
                $this->write("QUIT\r\n");
                $this->read();
            } catch (Throwable $e) {
                // the message is already accepted; a failing QUIT doesn't matter
            }
        }
        $this->close();
    }

    public function close()
    {
        if ($this->sock) {
            @fclose($this->sock);
        }
        $this->sock = null;
    }

    private function cryptoMethod()
    {
        $m = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
        if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) {
            $m |= STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
        }
        return $m;
    }

    private function ehlo()
    {
        $name = parse_url(mailer_config()['app_url'], PHP_URL_HOST) ?: 'localhost';
        if (!preg_match('/^[A-Za-z0-9.\-]+$/', $name) || mailer_is_loopback($name)) {
            $name = 'localhost';
        }
        $this->write('EHLO ' . $name . "\r\n");
        $reply = $this->read();
        if ($reply['code'] !== 250) {
            $this->command('HELO ' . $name, [250]);
            $this->ext = [];
            return;
        }
        $this->ext = [];
        foreach (array_slice($reply['lines'], 1) as $line) {
            $line = trim(substr($line, 4));
            if ($line === '') {
                continue;
            }
            $parts = preg_split('/[\s=]+/', $line);
            $key = strtoupper(array_shift($parts));
            $this->ext[$key] = array_map('strtoupper', $parts);
        }
    }

    private function login($user, $pass)
    {
        $mechs = $this->ext['AUTH'] ?? null;
        if ($mechs === null) {
            throw new MailerSmtpException('The server does not offer a login (AUTH). Check SMTP_ENCRYPTION and SMTP_PORT.');
        }
        if (in_array('LOGIN', $mechs, true)) {
            $this->command('AUTH LOGIN', [334]);
            $this->command(base64_encode($user), [334], 'AUTH LOGIN (username)');
            $this->command(base64_encode($pass), [235], 'Login');
        } elseif (in_array('PLAIN', $mechs, true)) {
            $this->command('AUTH PLAIN ' . base64_encode("\0" . $user . "\0" . $pass), [235], 'Login');
        } else {
            throw new MailerSmtpException('The server offers no supported login method (LOGIN or PLAIN).');
        }
    }

    /**
     * Send one command and check the reply code. $label replaces the command text in error
     * messages (used for the login lines, so their content never reaches a message).
     */
    private function command($line, array $expect, $label = null)
    {
        $this->write($line . "\r\n");
        $reply = $this->read();
        if (!in_array($reply['code'], $expect, true)) {
            $what = $label ?? strtok($line, ' :');
            throw new MailerSmtpException($what . ' failed: ' . $this->short($reply));
        }
        return $reply;
    }

    private function write($data)
    {
        if (!$this->sock) {
            throw new MailerSmtpException('Not connected to the mail server');
        }
        $len = strlen($data);
        $done = 0;
        while ($done < $len) {
            $n = @fwrite($this->sock, substr($data, $done, 65536));
            if ($n === false || $n === 0) {
                $meta = stream_get_meta_data($this->sock);
                throw new MailerSmtpException(!empty($meta['timed_out']) ? 'The mail server timed out' : 'The connection to the mail server was lost');
            }
            $done += $n;
        }
    }

    /** Read one reply (all its lines). Returns ['code' => int, 'lines' => [...], 'text' => '...']. */
    private function read()
    {
        $lines = [];
        while (true) {
            $line = @fgets($this->sock, 4096);
            if ($line === false) {
                $meta = $this->sock ? stream_get_meta_data($this->sock) : [];
                throw new MailerSmtpException(!empty($meta['timed_out']) ? 'The mail server timed out' : 'The mail server closed the connection');
            }
            $lines[] = rtrim($line, "\r\n");
            if (count($lines) > 200) {
                throw new MailerSmtpException('The mail server sent an unexpected answer');
            }
            if (strlen($line) < 4 || $line[3] !== '-') {
                break;
            }
        }
        return ['code' => (int) substr($lines[0], 0, 3), 'lines' => $lines, 'text' => implode(' ', $lines)];
    }

    private function short(array $reply)
    {
        return mb_substr(mailer_clean_header($reply['text']), 0, 160);
    }
}

/* =====================================================================
 * 4. Building the MIME message
 * ===================================================================== */

/** Header value as RFC 2047 encoded-words when it has non-ASCII characters (e.g. ₹). */
function mailer_encode_header($value)
{
    $value = mailer_clean_header($value);
    if (!preg_match('/[^\x20-\x7E]/', $value)) {
        return $value;
    }
    $words = [];
    $chunk = '';
    foreach (mb_str_split($value, 1, 'UTF-8') as $ch) {
        if (strlen($chunk . $ch) > 45) { // 45 bytes -> 60 base64 chars -> 72-char encoded-word (limit 75)
            $words[] = $chunk;
            $chunk = '';
        }
        $chunk .= $ch;
    }
    if ($chunk !== '') {
        $words[] = $chunk;
    }
    return implode("\r\n ", array_map(function ($w) {
        return '=?UTF-8?B?' . base64_encode($w) . '?=';
    }, $words));
}

/** "Name" <address> for From / To headers. */
function mailer_format_address($email, $name)
{
    $name = mailer_clean_header($name);
    if ($name === '') {
        return '<' . $email . '>';
    }
    if (preg_match('/[^\x20-\x7E]/', $name)) {
        return mailer_encode_header($name) . ' <' . $email . '>';
    }
    return '"' . addcslashes($name, '"\\') . '" <' . $email . '>';
}

/** Full message: headers + multipart/alternative body (plain text quoted-printable, HTML base64). */
function mailer_build_message(array $cfg, $to, $to_name, $subject, $html, $text)
{
    if (!mailer_valid_email($to) || !mailer_valid_email($cfg['from'])) {
        throw new MailerSmtpException('Invalid sender or recipient address');
    }
    $domain = substr(strrchr($cfg['from'], '@'), 1) ?: 'localhost';
    $boundary = '=_ps_' . bin2hex(random_bytes(12));
    $crlf = function ($s) {
        return preg_replace('/\r\n|\r|\n/', "\r\n", (string) $s);
    };

    // Product photos travel inside the email (see mailer_inline_images), so they show in Gmail
    // even when the shop runs on localhost or on a server Gmail cannot reach.
    [$html, $inline] = mailer_inline_images($cfg, (string) $html);

    $headers = [
        'Date: ' . date('r'),
        'From: ' . mailer_format_address($cfg['from'], $cfg['from_name']),
        'Reply-To: ' . mailer_format_address($cfg['from'], $cfg['from_name']), // customers' replies reach the shop inbox
        'To: ' . mailer_format_address($to, $to_name),
        'Subject: ' . mailer_encode_header($subject),
        'Message-ID: <' . bin2hex(random_bytes(16)) . '.' . time() . '@' . $domain . '>',
        'MIME-Version: 1.0',
        'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
        'Auto-Submitted: auto-generated',
        'X-Auto-Response-Suppress: All',
    ];

    $body = "This is a multi-part message in MIME format.\r\n\r\n"
        . '--' . $boundary . "\r\n"
        . "Content-Type: text/plain; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: quoted-printable\r\n\r\n"
        . quoted_printable_encode($crlf($text)) . "\r\n"
        . '--' . $boundary . "\r\n";

    $html_part = "Content-Type: text/html; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: base64\r\n\r\n"
        . rtrim(chunk_split(base64_encode((string) $html), 76, "\r\n")) . "\r\n";

    if (!$inline) {
        $body .= $html_part;
    } else {
        // multipart/related = the HTML plus the photos it shows (referenced as cid:...)
        $related = '=_psr_' . bin2hex(random_bytes(12));
        $body .= 'Content-Type: multipart/related; boundary="' . $related . '"' . "\r\n\r\n"
            . '--' . $related . "\r\n" . $html_part;
        foreach ($inline as $img) {
            $body .= '--' . $related . "\r\n"
                . 'Content-Type: ' . $img['type'] . '; name="' . $img['name'] . '"' . "\r\n"
                . "Content-Transfer-Encoding: base64\r\n"
                . 'Content-ID: <' . $img['cid'] . '>' . "\r\n"
                . 'Content-Disposition: inline; filename="' . $img['name'] . '"' . "\r\n\r\n"
                . rtrim(chunk_split(base64_encode($img['data']), 76, "\r\n")) . "\r\n";
        }
        $body .= '--' . $related . "--\r\n";
    }
    $body .= '--' . $boundary . "--\r\n";

    return implode("\r\n", $headers) . "\r\n\r\n" . $body;
}

/**
 * Swap links to the shop's own photos (uploads/...) for photos attached to the email (cid:...).
 * Only files that really are inside uploads/ are attached (path checked with realpath), only
 * jpg/png/gif/webp, at most 12 photos, 400 KB each and 2 MB in total. Anything else keeps its link.
 * Returns [new html, [['cid', 'type', 'name', 'data'], ...]].
 */
function mailer_inline_images(array $cfg, $html)
{
    $base = rtrim((string) ($cfg['app_url'] ?? ''), '/') . '/';
    $root = realpath(__DIR__ . '/../uploads');
    if ($base === '/' || $root === false || stripos($html, '<img') === false) {
        return [$html, []];
    }
    $types = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp'];
    $parts = [];
    $by_url = [];
    $total = 0;
    $html = preg_replace_callback('/(<img\b[^>]*?\bsrc=")([^"]+)(")/i', function ($m) use ($base, $root, $types, &$parts, &$by_url, &$total) {
        $url = html_entity_decode($m[2], ENT_QUOTES, 'UTF-8');
        if (isset($by_url[$url])) {
            return $m[1] . 'cid:' . $by_url[$url] . $m[3];
        }
        if (strpos($url, $base) !== 0 || count($parts) >= 12) {
            return $m[0];
        }
        $rel = rawurldecode(substr($url, strlen($base)));
        if (strpos($rel, 'uploads/') !== 0 || strpos($rel, "\0") !== false) {
            return $m[0];
        }
        $file = realpath(__DIR__ . '/../' . $rel);
        if ($file === false || strpos($file, $root . DIRECTORY_SEPARATOR) !== 0 || !is_file($file)) {
            return $m[0];
        }
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        $size = @filesize($file);
        if (!isset($types[$ext]) || $size === false || $size > 400000 || $total + $size > 2000000) {
            return $m[0];
        }
        $data = @file_get_contents($file);
        if ($data === false) {
            return $m[0];
        }
        $total += $size;
        $n = count($parts) + 1;
        $cid = 'photo' . $n . '.' . bin2hex(random_bytes(6)) . '@prostock';
        $parts[] = ['cid' => $cid, 'type' => $types[$ext], 'name' => 'photo' . $n . '.' . $ext, 'data' => $data];
        $by_url[$url] = $cid;
        return $m[1] . 'cid:' . $cid . $m[3];
    }, $html);
    return [$html, $parts];
}

/* =====================================================================
 * 5. Email layout and building blocks (tables + inline styles for Gmail / Outlook)
 * ===================================================================== */

/**
 * The frame every email shares: brand header, white card with $content, help box and footer.
 * Built from tables with inline styles (what Gmail, Outlook and phone mail apps all understand);
 * the small <style> block only makes the padding smaller on phones.
 */
function mailer_layout($preheader, $content)
{
    $font = MAILER_FONT;
    $brand = MAILER_BRAND;
    $site = store_e(mailer_url('index.php'));
    $shop = store_e(mailer_url('product-list.php'));
    $orders = store_e(mailer_url('buyer-orders.php'));
    $account = store_e(mailer_url('login.php'));
    $link = 'color:#475569;text-decoration:none;font-weight:600;';
    // Spacer after the preview text, so mail apps don't fill the preview with the body text
    $spacer = str_repeat('&#847;&zwnj;&nbsp;', 40);

    return '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="color-scheme" content="light">'
        . '<meta name="supported-color-schemes" content="light"><title>ProStock</title>'
        . '<style>@media only screen and (max-width:620px){.ps-pad{padding:22px 18px !important}.ps-head{padding:16px 18px !important}.ps-tag{display:none !important}h1{font-size:20px !important}}</style>'
        . '</head>'
        . '<body style="margin:0;padding:0;background:#eef2f7;-webkit-text-size-adjust:100%;">'
        . '<div style="display:none;max-height:0;overflow:hidden;opacity:0;color:#eef2f7;font-size:1px;line-height:1px;">' . store_e($preheader) . $spacer . '</div>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#eef2f7;">'
        . '<tr><td align="center" style="padding:28px 10px;">'
        . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px;">'

        // Header: logo + short promise
        . '<tr><td class="ps-head" bgcolor="' . $brand . '" style="background:' . $brand . ';background-image:linear-gradient(135deg,' . $brand . ' 0%,#1d4ed8 100%);border-radius:14px 14px 0 0;padding:20px 32px;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>'
        . '<td valign="middle"><a href="' . $site . '" style="font-family:' . $font . ';font-size:24px;font-weight:800;letter-spacing:-0.5px;color:#ffffff;text-decoration:none;">'
        . '<span style="display:inline-block;width:30px;height:30px;line-height:30px;text-align:center;background:#ffffff;color:' . $brand . ';border-radius:8px;font-size:17px;vertical-align:2px;margin-right:9px;">P</span>ProStock</a></td>'
        . '<td class="ps-tag" valign="middle" align="right" style="font-family:' . $font . ';font-size:12px;line-height:1.4;color:#dbeafe;">Trusted sellers<br>Pay on delivery</td>'
        . '</tr></table></td></tr>'

        // Main card
        . '<tr><td class="ps-pad" style="background:#ffffff;border-left:1px solid #e2e8f0;border-right:1px solid #e2e8f0;padding:32px;font-family:' . $font . ';font-size:15px;line-height:1.6;color:#334155;">'
        . $content
        . '</td></tr>'

        // Help strip
        . '<tr><td class="ps-pad" style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:0 0 14px 14px;padding:18px 32px;font-family:' . $font . ';font-size:13px;line-height:1.6;color:#475569;">'
        . '<strong style="color:#0f172a;">Need help?</strong> Just reply to this email and we will get back to you.'
        . '</td></tr>'

        // Footer
        . '<tr><td style="padding:22px 24px 8px;text-align:center;font-family:' . $font . ';font-size:13px;line-height:1.6;">'
        . '<a href="' . $shop . '" style="' . $link . '">Shop</a>&nbsp;&nbsp;&middot;&nbsp;&nbsp;'
        . '<a href="' . $orders . '" style="' . $link . '">My orders</a>&nbsp;&nbsp;&middot;&nbsp;&nbsp;'
        . '<a href="' . $account . '" style="' . $link . '">My account</a>'
        . '</td></tr>'
        . '<tr><td style="padding:4px 24px 12px;text-align:center;font-family:' . $font . ';font-size:12px;line-height:1.6;color:#94a3b8;">'
        . '&copy; ' . date('Y') . ' ProStock &middot; Shop from trusted sellers, pay on delivery<br>'
        . 'You get this email because you have an account on ProStock.'
        . '</td></tr>'
        . '</table></td></tr></table></body></html>';
}

function mailer_text_footer()
{
    return "\n--\nNeed help? Just reply to this email.\n"
        . 'Shop: ' . mailer_url('product-list.php') . "\nMy orders: " . mailer_url('buyer-orders.php') . "\n"
        . "You get this email because you have an account on ProStock.\n";
}

/**
 * Main heading. $icon (an emoji) is shown in a round badge above it; $tone colours the badge:
 * blue, green, amber, red.
 */
function mailer_h1($text, $icon = '', $tone = 'blue')
{
    $badge = '';
    if ($icon !== '') {
        $bg = ['blue' => '#eff6ff', 'green' => '#ecfdf5', 'amber' => '#fffbeb', 'red' => '#fef2f2'][$tone] ?? '#eff6ff';
        $badge = '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 16px;"><tr>'
            . '<td width="56" height="56" align="center" valign="middle" bgcolor="' . $bg . '" style="width:56px;height:56px;background:' . $bg . ';border-radius:28px;font-size:28px;line-height:56px;">'
            . $icon . '</td></tr></table>';
    }
    return $badge . '<h1 style="margin:0 0 14px;font-family:' . MAILER_FONT . ';font-size:24px;line-height:1.3;font-weight:800;letter-spacing:-0.3px;color:#0f172a;">' . store_e($text) . '</h1>';
}

function mailer_h2($text)
{
    return '<h2 style="margin:24px 0 10px;font-family:' . MAILER_FONT . ';font-size:16px;line-height:1.3;font-weight:700;color:#0f172a;">' . store_e($text) . '</h2>';
}

/** Paragraph; $html must already be escaped. */
function mailer_p($html, $style = '')
{
    return '<p style="margin:0 0 14px;font-family:' . MAILER_FONT . ';font-size:15px;line-height:1.6;color:#334155;' . $style . '">' . $html . '</p>';
}

function mailer_button($url, $label, $color = MAILER_BRAND)
{
    return '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:22px 0 8px;"><tr>'
        . '<td align="center" bgcolor="' . $color . '" style="background:' . $color . ';border-radius:8px;">'
        . '<a href="' . store_e($url) . '" style="display:inline-block;padding:12px 24px;font-family:' . MAILER_FONT . ';font-size:15px;font-weight:700;color:#ffffff;text-decoration:none;border-radius:8px;">'
        . store_e($label) . '</a></td></tr></table>';
}

function mailer_link($url, $label)
{
    return '<a href="' . store_e($url) . '" style="color:' . MAILER_BRAND . ';font-weight:600;text-decoration:underline;">' . store_e($label) . '</a>';
}

/** Coloured box; $html must already be escaped. Tones: grey, blue, green, amber, red. */
function mailer_box($html, $tone = 'grey')
{
    $tones = [
        'grey'  => ['#f8fafc', '#e2e8f0', '#334155'],
        'blue'  => ['#eff6ff', '#bfdbfe', '#1e3a8a'],
        'green' => ['#ecfdf5', '#a7f3d0', '#065f46'],
        'amber' => ['#fffbeb', '#fde68a', '#92400e'],
        'red'   => ['#fef2f2', '#fecaca', '#991b1b'],
    ];
    [$bg, $border, $color] = $tones[$tone] ?? $tones['grey'];
    return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:16px 0;">'
        . '<tr><td style="background:' . $bg . ';border:1px solid ' . $border . ';border-radius:10px;padding:14px 16px;font-family:' . MAILER_FONT . ';font-size:14px;line-height:1.55;color:' . $color . ';">'
        . $html . '</td></tr></table>';
}

/** Label / value rows; values must already be escaped. */
function mailer_kv(array $rows)
{
    $html = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">';
    foreach ($rows as [$label, $value]) {
        $html .= '<tr><td valign="top" style="padding:3px 12px 3px 0;font-family:' . MAILER_FONT . ';font-size:13px;color:#64748b;white-space:nowrap;width:130px;">' . store_e($label) . '</td>'
            . '<td valign="top" style="padding:3px 0;font-family:' . MAILER_FONT . ';font-size:14px;color:#0f172a;font-weight:600;">' . $value . '</td></tr>';
    }
    return $html . '</table>';
}

/** Text with line breaks kept (for addresses). */
function mailer_multiline($text)
{
    return nl2br(store_e(trim((string) $text)), false);
}

/**
 * Item table. $items: [['name', 'quantity', 'price', 'line_total', 'image' (relative path or null), 'store_name' (optional)], ...]
 */
function mailer_items_html(array $items, $show_store = false)
{
    $font = MAILER_FONT;
    $html = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:6px 0 0;border-collapse:collapse;">';
    foreach ($items as $it) {
        $img = !empty($it['image']) ? store_image($it['image'], true) : null;
        $thumb = $img
            ? '<img src="' . store_e(mailer_file_url($img)) . '" width="64" height="64" alt="' . store_e($it['name']) . '" style="display:block;width:64px;height:64px;border-radius:10px;object-fit:cover;border:1px solid #e2e8f0;">'
            : '<div style="width:64px;height:64px;line-height:64px;border-radius:10px;background:#f1f5f9;border:1px solid #e2e8f0;text-align:center;font-family:' . $font . ';font-size:22px;color:#94a3b8;">&#9634;</div>';
        $name = store_e($it['name']);
        if (!empty($it['product_id'])) {
            $name = '<a href="' . store_e(mailer_url('product.php?id=' . (int) $it['product_id'])) . '" style="color:#0f172a;text-decoration:none;">' . $name . '</a>';
        }
        $html .= '<tr>'
            . '<td width="78" valign="top" style="padding:12px 14px 12px 0;border-top:1px solid #e2e8f0;">' . $thumb . '</td>'
            . '<td valign="top" style="padding:12px 8px 12px 0;border-top:1px solid #e2e8f0;font-family:' . $font . ';">'
            . '<div style="font-size:15px;font-weight:700;color:#0f172a;line-height:1.4;">' . $name . '</div>'
            . '<div style="font-size:13px;color:#64748b;line-height:1.5;">Qty ' . (int) $it['quantity'] . ' &times; ' . store_e(store_money($it['price'])) . '</div>'
            . ($show_store && !empty($it['store_name']) ? '<div style="font-size:12px;color:#64748b;line-height:1.5;">Sold by ' . store_e($it['store_name']) . '</div>' : '')
            . '</td>'
            . '<td valign="top" align="right" style="padding:12px 0;border-top:1px solid #e2e8f0;font-family:' . $font . ';font-size:15px;font-weight:700;color:#0f172a;white-space:nowrap;">'
            . store_e(store_money($it['line_total'])) . '</td>'
            . '</tr>';
    }
    return $html . '</table>';
}

/** Totals under the item table. $rows: [[label, amount text, bold?], ...] */
function mailer_totals_html(array $rows)
{
    $html = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;">';
    foreach ($rows as $i => $row) {
        [$label, $value, $bold] = $row + [2 => false];
        $top = $i === 0 ? 'border-top:2px solid #e2e8f0;' : '';
        $size = $bold ? '16px' : '14px';
        $weight = $bold ? '800' : '500';
        $html .= '<tr><td style="padding:6px 0;' . $top . 'font-family:' . MAILER_FONT . ';font-size:' . $size . ';font-weight:' . $weight . ';color:#0f172a;">' . store_e($label) . '</td>'
            . '<td align="right" style="padding:6px 0;' . $top . 'font-family:' . MAILER_FONT . ';font-size:' . $size . ';font-weight:' . $weight . ';color:#0f172a;white-space:nowrap;">' . store_e($value) . '</td></tr>';
    }
    return $html . '</table>';
}

function mailer_items_text(array $items, $show_store = false)
{
    $out = '';
    foreach ($items as $it) {
        $out .= '- ' . $it['name'] . "\n  Qty " . (int) $it['quantity'] . ' x ' . store_money($it['price']) . ' = ' . store_money($it['line_total'])
            . ($show_store && !empty($it['store_name']) ? "\n  Sold by " . $it['store_name'] : '') . "\n";
    }
    return $out;
}

/** Step tracker: Placed -> Processing -> Shipped -> Delivered, built from order_timeline(). */
function mailer_tracker_html(array $timeline)
{
    $short = ['pending' => 'Placed', 'processing' => 'Processing', 'shipped' => 'Shipped', 'completed' => 'Delivered'];
    $font = MAILER_FONT;
    $cells = '';
    foreach ($timeline['steps'] as $step) {
        if (!isset($short[$step['key']])) {
            continue;
        }
        $state = $step['state'];
        $bar = $state === 'todo' ? '#e2e8f0' : MAILER_BRAND;
        if ($state === 'done') {
            $dot = '<td width="26" height="26" align="center" bgcolor="' . MAILER_BRAND . '" style="width:26px;height:26px;background:' . MAILER_BRAND . ';border-radius:13px;font-family:' . $font . ';font-size:14px;font-weight:700;color:#ffffff;line-height:26px;">&#10003;</td>';
            $color = '#0f172a';
        } elseif ($state === 'current') {
            $dot = '<td width="22" height="22" align="center" bgcolor="#ffffff" style="width:22px;height:22px;background:#ffffff;border:2px solid ' . MAILER_BRAND . ';border-radius:13px;font-family:' . $font . ';font-size:12px;font-weight:800;color:' . MAILER_BRAND . ';line-height:22px;">&#9679;</td>';
            $color = MAILER_BRAND;
        } else {
            $dot = '<td width="22" height="22" align="center" bgcolor="#ffffff" style="width:22px;height:22px;background:#ffffff;border:2px solid #cbd5e1;border-radius:13px;font-size:0;line-height:22px;">&nbsp;</td>';
            $color = '#94a3b8';
        }
        $when = $state === 'current' ? 'Now' : ($state === 'done' && !empty($step['time']) ? date('j M', strtotime($step['time'])) : '&nbsp;');
        $cells .= '<td width="25%" align="center" valign="top" style="padding:0 3px;">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr><td height="4" bgcolor="' . $bar . '" style="height:4px;background:' . $bar . ';border-radius:2px;font-size:0;line-height:0;">&nbsp;</td></tr></table>'
            . '<table role="presentation" cellpadding="0" cellspacing="0" border="0" align="center" style="margin:10px auto 6px;"><tr>' . $dot . '</tr></table>'
            . '<div style="font-family:' . $font . ';font-size:13px;font-weight:700;color:' . $color . ';line-height:1.3;">' . $short[$step['key']] . '</div>'
            . '<div style="font-family:' . $font . ';font-size:11px;color:#64748b;line-height:1.4;">' . $when . '</div>'
            . '</td>';
    }
    return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:18px 0 20px;"><tr>' . $cells . '</tr></table>';
}

function mailer_tracker_text(array $timeline)
{
    $short = ['pending' => 'Placed', 'processing' => 'Processing', 'shipped' => 'Shipped', 'completed' => 'Delivered'];
    $parts = [];
    foreach ($timeline['steps'] as $step) {
        if (isset($short[$step['key']])) {
            $mark = $step['state'] === 'done' ? '[x]' : ($step['state'] === 'current' ? '[>]' : '[ ]');
            $parts[] = $mark . ' ' . $short[$step['key']];
        }
    }
    return implode('  ->  ', $parts);
}

/* =====================================================================
 * 6. Data for the emails
 * ===================================================================== */

/** A user's name for the greeting, email and role. */
function mailer_user(PDO $pdo, $user_id)
{
    $stmt = $pdo->prepare("SELECT u.id, u.username, u.email, u.role,
                                  COALESCE(NULLIF(TRIM(u.name), ''), u.username) AS display_name,
                                  (SELECT COALESCE(NULLIF(sp.company_name, ''), u.username) FROM supplier_profile sp
                                   WHERE sp.user_id = u.id ORDER BY sp.id DESC LIMIT 1) AS store_name
                           FROM users u WHERE u.id = ?");
    $stmt->execute([(int) $user_id]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** The order, its buyer and its items (with each item's seller). */
function mailer_order(PDO $pdo, $order_id)
{
    $stmt = $pdo->prepare("SELECT o.*, u.email AS buyer_email, u.username AS buyer_username,
                                  COALESCE(NULLIF(TRIM(u.name), ''), u.username) AS buyer_name,
                                  bp.phone AS profile_phone, bp.address AS profile_address
                           FROM orders o JOIN users u ON u.id = o.user_id
                           LEFT JOIN buyer_profile bp ON bp.id = (SELECT MAX(b2.id) FROM buyer_profile b2 WHERE b2.user_id = u.id)
                           WHERE o.id = ?");
    $stmt->execute([(int) $order_id]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$order) {
        return null;
    }
    $stmt = $pdo->prepare("SELECT oi.product_id, oi.quantity, oi.price, p.name, p.image, p.supplier_id,
                                  su.email AS seller_email, COALESCE(NULLIF(TRIM(su.name), ''), su.username) AS seller_name,
                                  (SELECT COALESCE(NULLIF(sp.company_name, ''), su.username) FROM supplier_profile sp
                                   WHERE sp.user_id = su.id ORDER BY sp.id DESC LIMIT 1) AS store_name
                           FROM order_items oi
                           JOIN products p ON p.id = oi.product_id
                           JOIN users su ON su.id = p.supplier_id
                           WHERE oi.order_id = ? ORDER BY oi.id");
    $stmt->execute([(int) $order_id]);
    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $it) {
        $it['store_name'] = $it['store_name'] ?: $it['seller_name'];
        $it['line_total'] = round((float) $it['price'] * (int) $it['quantity'], 2);
        $items[] = $it;
    }
    $order['items'] = $items;
    $order['ship_name'] = trim((string) ($order['shipping_name'] ?? '')) ?: $order['buyer_name'];
    $order['ship_phone'] = trim((string) ($order['shipping_phone'] ?? '')) ?: (string) ($order['profile_phone'] ?? '');
    $order['ship_address'] = trim((string) ($order['shipping_address'] ?? '')) ?: (string) ($order['profile_address'] ?? '');
    $order['notes'] = trim((string) ($order['delivery_notes'] ?? ''));
    $order['when'] = date('j M Y, g:i A', strtotime((string) $order['created_at']));
    return $order;
}

/** The order's items grouped by seller: supplier_id => ['email', 'name', 'store', 'items' => [...], 'subtotal']. */
function mailer_order_sellers(array $order)
{
    $sellers = [];
    foreach ($order['items'] as $it) {
        $sid = (int) $it['supplier_id'];
        if (!isset($sellers[$sid])) {
            $sellers[$sid] = ['id' => $sid, 'email' => $it['seller_email'], 'name' => $it['seller_name'], 'store' => $it['store_name'], 'items' => [], 'subtotal' => 0.0];
        }
        $sellers[$sid]['items'][] = $it;
        $sellers[$sid]['subtotal'] += $it['line_total'];
    }
    return $sellers;
}

function mailer_ship_html(array $order)
{
    $html = '<div style="font-size:12px;font-weight:700;letter-spacing:.5px;text-transform:uppercase;color:#64748b;margin-bottom:4px;">Delivery address</div>'
        . '<div style="font-weight:700;color:#0f172a;">' . store_e($order['ship_name']) . '</div>'
        . ($order['ship_phone'] !== '' ? '<div>Phone: ' . store_e($order['ship_phone']) . '</div>' : '')
        . ($order['ship_address'] !== '' ? '<div>' . mailer_multiline($order['ship_address']) . '</div>' : '')
        . ($order['notes'] !== '' ? '<div style="margin-top:6px;color:#64748b;">Delivery note: ' . store_e($order['notes']) . '</div>' : '');
    return mailer_box($html);
}

function mailer_ship_text(array $order)
{
    return "Delivery address:\n" . $order['ship_name'] . "\n"
        . ($order['ship_phone'] !== '' ? 'Phone: ' . $order['ship_phone'] . "\n" : '')
        . ($order['ship_address'] !== '' ? $order['ship_address'] . "\n" : '')
        . ($order['notes'] !== '' ? 'Delivery note: ' . $order['notes'] . "\n" : '');
}

/* =====================================================================
 * 7. The emails (each one never throws: problems only go to the PHP error log)
 * ===================================================================== */

/** Welcome email after registration (buyer or seller variant). */
function mailer_send_welcome(PDO $pdo, $user_id)
{
    try {
        $u = mailer_user($pdo, $user_id);
        if (!$u || !in_array($u['role'], ['buyer', 'supplier'], true)) {
            return;
        }
        $name = $u['display_name'];
        $hi = mailer_p('Hi ' . store_e($name) . ',');
        $account = mailer_box(mailer_kv([['Username', store_e($u['username'])], ['Email', store_e($u['email'])]]));

        if ($u['role'] === 'buyer') {
            $steps = [
                ['Browse the shop', 'Products from trusted sellers, with photos, prices and stock shown clearly.'],
                ['Pay on delivery', 'No online payment needed. You pay when your order arrives.'],
                ['Track every order', 'See each step (placed, packed, shipped, delivered) in My Orders. We email you at every step too.'],
            ];
            $list = '';
            $list_text = '';
            foreach ($steps as $i => [$t, $d]) {
                $list .= '<tr><td valign="top" style="padding:6px 12px 6px 0;"><div style="width:26px;height:26px;line-height:26px;border-radius:13px;background:#eff6ff;color:' . MAILER_BRAND . ';text-align:center;font-family:' . MAILER_FONT . ';font-weight:800;font-size:13px;">' . ($i + 1) . '</div></td>'
                    . '<td valign="top" style="padding:6px 0;font-family:' . MAILER_FONT . ';font-size:14px;line-height:1.5;color:#334155;"><strong style="color:#0f172a;">' . store_e($t) . '</strong><br>' . store_e($d) . '</td></tr>';
                $list_text .= ($i + 1) . '. ' . $t . ': ' . $d . "\n";
            }
            $html = mailer_layout('Your ProStock account is ready. Start shopping and pay on delivery.',
                mailer_h1('Welcome to ProStock!', '&#x1F44B;') . $hi
                . mailer_p('Your account is ready. Here is how shopping on ProStock works:')
                . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">' . $list . '</table>'
                . mailer_button(mailer_url('product-list.php'), 'Start shopping')
                . mailer_p('Already ordered something? ' . mailer_link(mailer_url('buyer-orders.php'), 'Track your orders') . '.', 'font-size:14px;')
                . $account);
            $text = "Hi $name,\n\nWelcome to ProStock! Your account is ready.\n\n" . $list_text
                . "\nStart shopping: " . mailer_url('product-list.php') . "\nTrack your orders: " . mailer_url('buyer-orders.php')
                . "\n\nUsername: {$u['username']}\nEmail: {$u['email']}\n" . mailer_text_footer();
            mailer_queue($pdo, $u['email'], $name, 'Welcome to ProStock, ' . $name . '!', 'welcome_buyer', $html, $text, 'user', $u['id']);
            return;
        }

        $store = $u['store_name'] ?: $name;
        $next = [
            ['Add your products', 'Add photos, prices and stock now. They appear in the shop as soon as your store is approved.', mailer_url('add-product.php'), 'Add a product'],
            ['Complete your store profile', 'Check your store name, address and phone number. Buyers and our team see them.', mailer_url('supplier-profile.php'), 'Store profile'],
            ['Watch the Seller Hub', 'New orders, stock alerts and sales show up there. We also email you about every new order.', mailer_url('supplier-dashboard.php'), 'Seller Hub'],
        ];
        $list = '';
        $list_text = '';
        foreach ($next as $i => [$t, $d, $url, $label]) {
            $list .= '<tr><td valign="top" style="padding:6px 12px 6px 0;"><div style="width:26px;height:26px;line-height:26px;border-radius:13px;background:#eff6ff;color:' . MAILER_BRAND . ';text-align:center;font-family:' . MAILER_FONT . ';font-weight:800;font-size:13px;">' . ($i + 1) . '</div></td>'
                . '<td valign="top" style="padding:6px 0;font-family:' . MAILER_FONT . ';font-size:14px;line-height:1.5;color:#334155;"><strong style="color:#0f172a;">' . store_e($t) . '</strong><br>' . store_e($d) . ' ' . mailer_link($url, $label . ' →') . '</td></tr>';
            $list_text .= ($i + 1) . '. ' . $t . ': ' . $d . "\n   " . $url . "\n";
        }
        $html = mailer_layout('Your seller account is ready. Your store is waiting for approval.',
            mailer_h1('Welcome to ProStock, ' . $store . '!', '&#x1F3EA;') . $hi
            . mailer_p('Your seller account is ready. Thank you for joining ProStock.')
            . mailer_box('<strong>Your store is waiting for approval.</strong><br>Our team checks every new store before its products go live. We will email you as soon as your store is approved.', 'amber')
            . mailer_h2('What to do next')
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">' . $list . '</table>'
            . mailer_button(mailer_url('supplier-dashboard.php'), 'Open Seller Hub')
            . $account);
        $text = "Hi $name,\n\nWelcome to ProStock! Your seller account for $store is ready.\n\n"
            . "Your store is waiting for approval. Our team checks every new store before its products go live. We will email you when it is approved.\n\n"
            . "What to do next:\n" . $list_text . "\nSeller Hub: " . mailer_url('supplier-dashboard.php')
            . "\n\nUsername: {$u['username']}\nEmail: {$u['email']}\n" . mailer_text_footer();
        mailer_queue($pdo, $u['email'], $name, 'Welcome to ProStock: ' . $store . ' is waiting for approval', 'welcome_seller', $html, $text, 'user', $u['id']);
    } catch (Throwable $e) {
        error_log('mailer_send_welcome failed: ' . $e->getMessage());
    }
}

/** After checkout: confirmation to the buyer, and a "new order" email to each seller with only their items. */
function mailer_send_order_placed(PDO $pdo, $order_id)
{
    try {
        $o = mailer_order($pdo, $order_id);
        if (!$o || !$o['items']) {
            return;
        }
        $id = (int) $o['id'];
        $total = store_money($o['total_amount']);
        $track = mailer_url('order-details.php?id=' . $id);
        $timeline = order_timeline($pdo, $o);
        $units = array_sum(array_column($o['items'], 'quantity'));

        // --- Buyer ---
        $html = mailer_layout('Order #' . $id . ' placed: ' . $total . ', pay on delivery.',
            mailer_h1('Thank you for your order!', '&#x1F6CD;&#xFE0F;', 'green')
            . mailer_p('Hi ' . store_e($o['buyer_name']) . ',')
            . mailer_p('We have received your order and sent it to the seller. We will email you when it is packed, shipped and delivered.')
            . mailer_tracker_html($timeline)
            . mailer_box(mailer_kv([
                ['Order number', '#' . $id],
                ['Placed on', store_e($o['when'])],
                ['Payment', 'Pay on delivery'],
            ]))
            . mailer_h2('Your items (' . $units . ')')
            . mailer_items_html($o['items'], true)
            . mailer_totals_html([['Items', $total], ['Delivery', 'Free'], ['Total to pay on delivery', $total, true]])
            . mailer_box('<strong>Pay on delivery:</strong> please keep ' . store_e($total) . ' ready. You pay when your order arrives, no online payment is needed.', 'blue')
            . mailer_ship_html($o)
            . mailer_button($track, 'Track your order')
            . mailer_p('Changed your mind? You can cancel for free while the order is still pending, on the ' . mailer_link($track, 'order page') . '.', 'font-size:13px;color:#64748b;'));
        $text = "Hi {$o['buyer_name']},\n\nThank you for your order! We have received it and sent it to the seller.\n\n"
            . "Order number: #$id\nPlaced on: {$o['when']}\nPayment: Pay on delivery\n\n"
            . mailer_tracker_text($timeline) . "\n\nYour items:\n" . mailer_items_text($o['items'], true)
            . "\nDelivery: Free\nTotal to pay on delivery: $total\n\n" . mailer_ship_text($o)
            . "\nTrack your order: $track\nYou can cancel for free while the order is still pending.\n" . mailer_text_footer();
        mailer_queue($pdo, $o['buyer_email'], $o['buyer_name'], 'Order #' . $id . ' placed: thank you for shopping on ProStock', 'order_confirmation', $html, $text, 'order', $id);

        // --- Each seller: only their own items ---
        foreach (mailer_order_sellers($o) as $s) {
            $sub = store_money($s['subtotal']);
            $n = array_sum(array_column($s['items'], 'quantity'));
            $view = mailer_url('order-details.php?id=' . $id);
            $html = mailer_layout('New order #' . $id . ': ' . $n . ' item' . ($n === 1 ? '' : 's') . ' to pack (' . $sub . ').',
                mailer_h1('New order #' . $id . ' for ' . $s['store'], '&#x1F6D2;', 'green')
                . mailer_p('Hi ' . store_e($s['name']) . ',')
                . mailer_p('Good news: ' . store_e($o['ship_name']) . ' ordered from your store. Please pack these items and mark the order as <strong>Processing</strong> in the Seller Hub.')
                . mailer_box(mailer_kv([
                    ['Order number', '#' . $id],
                    ['Placed on', store_e($o['when'])],
                    ['Payment', 'Pay on delivery'],
                ]))
                . mailer_h2('Items from your store (' . $n . ')')
                . mailer_items_html($s['items'])
                . mailer_totals_html([['Your subtotal', $sub, true]])
                . mailer_ship_html($o)
                . mailer_button($view, 'View order in Seller Hub')
                . mailer_p('All your orders: ' . mailer_link(mailer_url('supplier-orders.php'), 'Seller Hub orders') . '.', 'font-size:13px;color:#64748b;'));
            $text = "Hi {$s['name']},\n\nNew order #$id for {$s['store']}. Please pack these items and mark the order as Processing in the Seller Hub.\n\n"
                . "Order number: #$id\nPlaced on: {$o['when']}\nPayment: Pay on delivery\n\nItems from your store:\n" . mailer_items_text($s['items'])
                . "\nYour subtotal: $sub\n\n" . mailer_ship_text($o) . "\nView the order: $view\nAll orders: " . mailer_url('supplier-orders.php') . "\n" . mailer_text_footer();
            mailer_queue($pdo, $s['email'], $s['name'], 'New order #' . $id . ': ' . $n . ' item' . ($n === 1 ? '' : 's') . ' to pack (' . $sub . ')', 'seller_new_order', $html, $text, 'order', $id);
        }
    } catch (Throwable $e) {
        error_log('mailer_send_order_placed failed: ' . $e->getMessage());
    }
}

/**
 * Status email to the buyer after an admin or seller changed the status.
 * $actor_role: admin | supplier (used to say who cancelled). 'pending' (order re-opened) sends nothing.
 */
function mailer_send_order_status(PDO $pdo, $order_id, $status, $actor_role = 'admin')
{
    try {
        if (!in_array($status, ['processing', 'shipped', 'completed', 'cancelled'], true)) {
            return;
        }
        $o = mailer_order($pdo, $order_id);
        if (!$o || ($o['status'] ?? '') !== $status) {
            return; // changed again in the meantime
        }
        $id = (int) $o['id'];
        $total = store_money($o['total_amount']);
        $track = mailer_url('order-details.php?id=' . $id);
        $name = $o['buyer_name'];
        $timeline = order_timeline($pdo, $o);
        $hi = mailer_p('Hi ' . store_e($name) . ',');
        $items = mailer_items_html($o['items'], true) . mailer_totals_html([['Order total', $total, true]]);
        $items_text = mailer_items_text($o['items'], true) . 'Order total: ' . $total . "\n";

        switch ($status) {
            case 'processing':
                $subject = 'Order #' . $id . ' is being packed';
                $pre = 'The seller confirmed your order and is packing it.';
                $body = mailer_h1('Your order is being packed', '&#x1F4E6;') . $hi
                    . mailer_p('Good news! The seller has confirmed order <strong>#' . $id . '</strong> and is packing it now. We will email you again when it ships.')
                    . mailer_tracker_html($timeline);
                $lead = "Good news! The seller has confirmed order #$id and is packing it now. We will email you again when it ships.";
                break;
            case 'shipped':
                $subject = 'Order #' . $id . ' is on its way';
                $pre = 'Your order has shipped. Keep ' . $total . ' ready to pay on delivery.';
                $body = mailer_h1('Your order is on its way', '&#x1F69A;') . $hi
                    . mailer_p('Order <strong>#' . $id . '</strong> has left the seller and is on its way to you.')
                    . mailer_tracker_html($timeline)
                    . mailer_box('<strong>Pay on delivery:</strong> please keep ' . store_e($total) . ' ready for the delivery person.', 'blue')
                    . mailer_ship_html($o);
                $lead = "Order #$id has left the seller and is on its way to you.\nPay on delivery: please keep $total ready.\n\n" . mailer_ship_text($o);
                break;
            case 'completed':
                $subject = 'Order #' . $id . ' was delivered';
                $pre = 'Your order was delivered. Tell other shoppers what you think.';
                $reviews = '';
                $reviews_text = '';
                $seen = [];
                foreach ($o['items'] as $it) {
                    $pid = (int) $it['product_id'];
                    if (isset($seen[$pid])) {
                        continue;
                    }
                    $seen[$pid] = true;
                    $url = mailer_url('product.php?id=' . $pid . '#reviews');
                    $reviews .= '<tr><td style="padding:8px 0;border-top:1px solid #e2e8f0;font-family:' . MAILER_FONT . ';font-size:14px;color:#0f172a;font-weight:600;">' . store_e($it['name']) . '</td>'
                        . '<td align="right" style="padding:8px 0;border-top:1px solid #e2e8f0;white-space:nowrap;">'
                        . '<a href="' . store_e($url) . '" style="display:inline-block;padding:7px 14px;border:1px solid ' . MAILER_BRAND . ';border-radius:8px;font-family:' . MAILER_FONT . ';font-size:13px;font-weight:700;color:' . MAILER_BRAND . ';text-decoration:none;">&#9733; Write a review</a></td></tr>';
                    $reviews_text .= '- ' . $it['name'] . ': ' . $url . "\n";
                }
                $body = mailer_h1('Your order was delivered', '&#x1F389;', 'green') . $hi
                    . mailer_p('Order <strong>#' . $id . '</strong> was delivered. We hope you enjoy it!')
                    . mailer_tracker_html($timeline)
                    . mailer_h2('How was it?')
                    . mailer_p('Your review helps other shoppers and the seller. It only takes a minute.', 'font-size:14px;')
                    . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;">' . $reviews . '</table>';
                $lead = "Order #$id was delivered. We hope you enjoy it!\n\nHow was it? Write a review:\n" . $reviews_text;
                break;
            default: // cancelled
                $who = $actor_role === 'supplier' ? 'The seller cancelled this order.' : 'ProStock cancelled this order.';
                $subject = 'Order #' . $id . ' was cancelled';
                $pre = $who . ' You will not be charged.';
                $body = mailer_h1('Your order was cancelled', '&#x274C;', 'red') . $hi
                    . mailer_box('<strong>' . store_e($who) . '</strong><br>Order #' . $id . ' will not be delivered. You pay on delivery, so you have not been charged anything.', 'red')
                    . mailer_p('The items went back into stock, so you can order them again at any time.');
                $lead = "$who\nOrder #$id will not be delivered. You pay on delivery, so you have not been charged anything.";
        }

        $html = mailer_layout($pre, $body
            . mailer_h2('Order #' . $id)
            . $items
            . mailer_button($track, $status === 'cancelled' ? 'View order' : 'Track your order')
            . ($status === 'cancelled' ? mailer_p(mailer_link(mailer_url('product-list.php'), 'Continue shopping'), 'font-size:14px;') : ''));
        $text = "Hi $name,\n\n" . $lead . "\n\n" . ($status !== 'cancelled' ? mailer_tracker_text($timeline) . "\n\n" : '')
            . "Order #$id:\n" . $items_text . "\n" . ($status === 'cancelled' ? 'View order: ' : 'Track your order: ') . $track . "\n" . mailer_text_footer();
        mailer_queue($pdo, $o['buyer_email'], $name, $subject, 'order_' . ($status === 'completed' ? 'delivered' : $status), $html, $text, 'order', $id);
    } catch (Throwable $e) {
        error_log('mailer_send_order_status failed: ' . $e->getMessage());
    }
}

/** The buyer cancelled: confirmation to the buyer and a notice to every seller in the order. */
function mailer_send_buyer_cancelled(PDO $pdo, $order_id)
{
    try {
        $o = mailer_order($pdo, $order_id);
        if (!$o || ($o['status'] ?? '') !== 'cancelled') {
            return;
        }
        $id = (int) $o['id'];
        $total = store_money($o['total_amount']);
        $view = mailer_url('order-details.php?id=' . $id);

        $html = mailer_layout('You cancelled order #' . $id . '. Nothing to pay.',
            mailer_h1('Your order was cancelled', '&#x274C;', 'red')
            . mailer_p('Hi ' . store_e($o['buyer_name']) . ',')
            . mailer_box('<strong>You cancelled order #' . $id . '.</strong><br>The sellers have been told, so nothing will be delivered and you have nothing to pay.', 'red')
            . mailer_h2('Cancelled items')
            . mailer_items_html($o['items'], true)
            . mailer_totals_html([['Order total', $total, true]])
            . mailer_button(mailer_url('product-list.php'), 'Continue shopping')
            . mailer_p('Order details: ' . mailer_link($view, 'order #' . $id), 'font-size:13px;color:#64748b;'));
        $text = "Hi {$o['buyer_name']},\n\nYou cancelled order #$id. The sellers have been told, so nothing will be delivered and you have nothing to pay.\n\n"
            . "Cancelled items:\n" . mailer_items_text($o['items'], true) . "Order total: $total\n\nOrder details: $view\nContinue shopping: " . mailer_url('product-list.php') . "\n" . mailer_text_footer();
        mailer_queue($pdo, $o['buyer_email'], $o['buyer_name'], 'Order #' . $id . ' was cancelled', 'order_cancelled', $html, $text, 'order', $id);

        foreach (mailer_order_sellers($o) as $s) {
            $html = mailer_layout('The buyer cancelled order #' . $id . '. Do not ship these items.',
                mailer_h1('Order #' . $id . ' was cancelled', '&#x26A0;&#xFE0F;', 'amber')
                . mailer_p('Hi ' . store_e($s['name']) . ',')
                . mailer_box('<strong>The buyer cancelled order #' . $id . '.</strong><br>Please do not pack or ship these items. They went back into your stock automatically.', 'red')
                . mailer_h2('Items from your store')
                . mailer_items_html($s['items'])
                . mailer_totals_html([['Your subtotal', store_money($s['subtotal']), true]])
                . mailer_button($view, 'View order in Seller Hub'));
            $text = "Hi {$s['name']},\n\nThe buyer cancelled order #$id. Please do not pack or ship these items. They went back into your stock automatically.\n\n"
                . "Items from your store:\n" . mailer_items_text($s['items']) . 'Your subtotal: ' . store_money($s['subtotal']) . "\n\nView the order: $view\n" . mailer_text_footer();
            mailer_queue($pdo, $s['email'], $s['name'], 'Order #' . $id . ' was cancelled by the buyer', 'seller_order_cancelled', $html, $text, 'order', $id);
        }
    } catch (Throwable $e) {
        error_log('mailer_send_buyer_cancelled failed: ' . $e->getMessage());
    }
}

/** Seller approval result. $status: approved | rejected ('pending' sends nothing). */
function mailer_send_seller_review(PDO $pdo, $seller_id, $status, $note = '')
{
    try {
        if (!in_array($status, ['approved', 'rejected'], true)) {
            return;
        }
        $u = mailer_user($pdo, $seller_id);
        if (!$u || $u['role'] !== 'supplier') {
            return;
        }
        $name = $u['display_name'];
        $store = $u['store_name'] ?: $name;
        $note = trim((string) $note);

        if ($status === 'approved') {
            $hub = mailer_url('supplier-dashboard.php');
            $html = mailer_layout('Your store is approved. Your products are now in the shop.',
                mailer_h1('Your store is approved!', '&#x1F389;', 'green')
                . mailer_p('Hi ' . store_e($name) . ',')
                . mailer_box('<strong>' . store_e($store) . ' is now live on ProStock.</strong><br>Your products are visible in the shop and buyers can order them.', 'green')
                . ($note !== '' ? mailer_p('Note from our team: <em>' . store_e($note) . '</em>') : '')
                . mailer_h2('Tips for your first sales')
                . mailer_p('&bull; Use clear photos and honest descriptions.<br>&bull; Keep your stock numbers up to date, so buyers never order something you don\'t have.<br>&bull; Mark new orders as Processing quickly. Buyers get an email at every step.', 'font-size:14px;')
                . mailer_button($hub, 'Open Seller Hub')
                . mailer_p('Add more products: ' . mailer_link(mailer_url('add-product.php'), 'Add a product'), 'font-size:13px;color:#64748b;'));
            $text = "Hi $name,\n\nGood news: $store is approved and now live on ProStock. Your products are visible in the shop and buyers can order them.\n"
                . ($note !== '' ? "\nNote from our team: $note\n" : '')
                . "\nTips:\n- Use clear photos and honest descriptions.\n- Keep your stock numbers up to date.\n- Mark new orders as Processing quickly.\n\nSeller Hub: $hub\n" . mailer_text_footer();
            mailer_queue($pdo, $u['email'], $name, 'Your store ' . $store . ' is approved', 'seller_approved', $html, $text, 'user', $u['id']);
            return;
        }

        $profile = mailer_url('supplier-profile.php');
        $html = mailer_layout('Your store needs a few changes before it can go live.',
            mailer_h1('Your store needs some changes', '&#x1F4DD;', 'amber')
            . mailer_p('Hi ' . store_e($name) . ',')
            . mailer_p('Thank you for setting up ' . store_e($store) . '. We could not approve your store yet, so your products are not in the shop for now.')
            . mailer_box('<strong>Reason from our team:</strong><br>' . ($note !== '' ? store_e($note) : 'No reason was given.'), 'red')
            . mailer_h2('How to fix it')
            . mailer_p('1. Open your store profile and correct the details mentioned above.<br>2. Save the profile. Your store then goes back to our team for review automatically.<br>3. We will email you again when it has been checked.', 'font-size:14px;')
            . mailer_button($profile, 'Update store profile'));
        $text = "Hi $name,\n\nWe could not approve your store $store yet, so your products are not in the shop for now.\n\n"
            . 'Reason from our team: ' . ($note !== '' ? $note : 'No reason was given.') . "\n\n"
            . "How to fix it:\n1. Open your store profile and correct the details mentioned above.\n2. Save the profile. Your store then goes back to our team for review automatically.\n3. We will email you again when it has been checked.\n\n"
            . "Store profile: $profile\n" . mailer_text_footer();
        mailer_queue($pdo, $u['email'], $name, 'Your store ' . $store . ' needs changes before approval', 'seller_rejected', $html, $text, 'user', $u['id']);
    } catch (Throwable $e) {
        error_log('mailer_send_seller_review failed: ' . $e->getMessage());
    }
}

/** Labels for the template names (admin page filter). */
function mailer_templates()
{
    return [
        'welcome_buyer'          => 'Welcome (buyer)',
        'welcome_seller'         => 'Welcome (seller)',
        'order_confirmation'     => 'Order confirmation',
        'seller_new_order'       => 'New order (seller)',
        'order_processing'       => 'Order processing',
        'order_shipped'          => 'Order shipped',
        'order_delivered'        => 'Order delivered',
        'order_cancelled'        => 'Order cancelled',
        'seller_order_cancelled' => 'Order cancelled (seller)',
        'seller_approved'        => 'Store approved',
        'seller_rejected'        => 'Store rejected',
        'test'                   => 'Test email',
    ];
}
