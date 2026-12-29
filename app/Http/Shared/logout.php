<?php
session_start();
require_once APP_ROOT . '/includes/DailyLogger.php';
writeDailyLog('LOGOUT', 'Usuário encerrou a sessão.', 'SUCESSO');
// Destroi a sessão e redireciona para o login
$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', [
        'expires' => time() - 42000,
        'path' => $params['path'],
        'domain' => $params['domain'],
        'secure' => $params['secure'],
        'httponly' => $params['httponly'],
        'samesite' => $params['samesite'] ?? 'Lax',
    ]);
}
session_destroy();
header('Location: intranet_login.php');
exit();
