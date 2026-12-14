<?php
/**
 * Configuration for the ProStock Python Intelligence Microservice.
 * Defaults to local http://127.0.0.1:5000, or override via PYTHON_SERVICE_URL
 * env var / config/ai-secrets.php when deployed on Render / Vercel.
 */

/**
 * Is the optional Python service worth calling?
 * Free PHP hosting (InfinityFree etc.) cannot run Python, and every feature has a PHP version
 * (includes/smart.php, includes/qr.php, includes/xlsx.php) that gives the same results.
 * So Python is only tried when it was set up on purpose (PYTHON_SERVICE_URL / ai-secrets.php)
 * or when the site runs on this PC (localhost), where start-python-service.bat can run it.
 * PYTHON_SERVICE=off switches it off everywhere.
 */
function python_service_enabled(): bool
{
    if (strtolower((string) getenv('PYTHON_SERVICE')) === 'off') {
        return false;
    }
    if (trim((string) (getenv('PYTHON_SERVICE_URL') ?: '')) !== '') {
        return true;
    }
    $secrets = __DIR__ . '/ai-secrets.php';
    if (is_file($secrets)) {
        $local = include $secrets;
        if (is_array($local) && !empty($local['python_service_url'])) {
            return true;
        }
    }
    $host = strtolower((string) preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? ''));
    return in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]'], true);
}

function python_service_url(): string
{
    $url = trim((string) (getenv('PYTHON_SERVICE_URL') ?: ''));
    $secrets = __DIR__ . '/ai-secrets.php';
    if ($url === '' && is_file($secrets)) {
        $local = include $secrets;
        if (is_array($local) && !empty($local['python_service_url'])) {
            $url = trim((string) $local['python_service_url']);
        }
    }
    if ($url === '') {
        $url = 'http://127.0.0.1:5000';
    }
    return rtrim($url, '/');
}
