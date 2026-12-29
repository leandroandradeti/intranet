<?php

if (!defined('APP_ROOT')) {
    define('APP_ROOT', dirname(__DIR__));
}

require_once APP_ROOT . '/includes/AppConfig.php';
appLoadEnvFile(APP_ROOT . '/.env');

require_once APP_ROOT . '/includes/DailyLogger.php';
require_once APP_ROOT . '/includes/Security.php';
require_once APP_ROOT . '/includes/Theme.php';
set_error_handler('dailyLogHandlePhpError');
register_shutdown_function('dailyLogHandleShutdown');

$requestIsHttps = (
    !empty($_SERVER['HTTPS'])
    && strtolower((string)$_SERVER['HTTPS']) !== 'off'
) || (int)($_SERVER['SERVER_PORT'] ?? 0) === 443;
if (!$requestIsHttps && !appIsLocalEnvironment()) {
    $requestUri = (string)($_SERVER['REQUEST_URI'] ?? '/intranet/');
    if (
        $requestUri === ''
        || $requestUri[0] !== '/'
        || str_starts_with($requestUri, '//')
        || preg_match('/[\r\n]/', $requestUri) === 1
    ) {
        $requestUri = '/intranet/';
    }
    $redirectStatus = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'GET' ? 302 : 308;
    header('Location: https://127.0.0.1' . $requestUri, true, $redirectStatus);
    exit;
}

ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');

if (session_status() === PHP_SESSION_NONE) {
    session_name('PHPSESSID');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'domain' => '',
        'secure' => isset($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: geolocation=(), camera=(), microphone=(), usb=()');
header("Content-Security-Policy-Report-Only: default-src 'self'; base-uri 'self'; frame-ancestors 'none'; object-src 'none'; img-src 'self' data: blob:; font-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self' 'unsafe-inline'; connect-src 'self'; form-action 'self'");

if (getcwd() !== APP_ROOT) {
    chdir(APP_ROOT);
}
