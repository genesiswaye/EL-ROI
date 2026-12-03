<?php
/**
 * Application bootstrap: configuration, error handling and shared helpers.
 * Loaded automatically by config/database.php, so every page that talks to
 * the database gets it.
 */

require_once __DIR__ . '/env.php';

if (!defined('SL_APP_BOOTSTRAPPED')) {
    define('SL_APP_BOOTSTRAPPED', true);

    define('APP_ENV', (string) env('APP_ENV', 'local'));
    define('APP_DEBUG', (bool) env('APP_DEBUG', APP_ENV === 'local'));
    // Public base URL without trailing slash, e.g. https://studentlancer.net
    define('APP_URL', rtrim((string) env('APP_URL', 'http://localhost'), '/'));
    define('APP_ROOT', dirname(__DIR__));

    /* ---------- Error handling ---------- */
    $logDir = APP_ROOT . '/storage/logs';
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0775, true);
    }
    error_reporting(E_ALL);
    ini_set('log_errors', '1');
    ini_set('error_log', $logDir . '/php-error.log');
    ini_set('display_errors', APP_DEBUG ? '1' : '0');

    date_default_timezone_set((string) env('APP_TIMEZONE', 'Africa/Lagos'));
}

if (!function_exists('app_url')) {

    /** Absolute URL for a path relative to the site root. */
    function app_url(string $path = ''): string
    {
        return APP_URL . '/' . ltrim($path, '/');
    }

    /** HTML-escape helper. */
    function e($value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }

    /* ---------- CSRF protection ---------- */

    /** The university this installation serves (UNIVERSITY_NAME in .env). */
    function sl_university_name(): string
    {
        return (string) env('UNIVERSITY_NAME', 'Covenant University');
    }

    function csrf_token(): string
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }

    function csrf_field(): string
    {
        return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
    }

    /** Abort the request unless the POSTed CSRF token matches the session. */
    function csrf_verify(): void
    {
        $sent = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        if (
            empty($_SESSION['csrf_token']) ||
            !is_string($sent) ||
            !hash_equals($_SESSION['csrf_token'], $sent)
        ) {
            http_response_code(419);
            $msg = 'Your session expired or the form is invalid. Please go back, refresh the page and try again.';
            $isJson = isset($_SERVER['HTTP_X_CSRF_TOKEN'])
                || stripos((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') !== false;
            if ($isJson) {
                header('Content-Type: application/json; charset=utf-8');
                exit(json_encode(['error' => $msg, 'reply' => 'Your session expired. Please refresh the page and try again.']));
            }
            exit($msg);
        }
    }

    /**
     * Only allow redirects to local relative paths (prevents open redirects
     * through ?return= parameters).
     */
    function safe_return_url(?string $url, string $fallback): string
    {
        if (!is_string($url) || $url === '') {
            return $fallback;
        }
        if (preg_match('#^(?:[a-z][a-z0-9+.-]*:|//|\\\\)#i', $url)) {
            return $fallback;
        }
        return $url;
    }
}
