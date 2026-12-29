<?php

declare(strict_types=1);

require_once APP_ROOT . '/includes/Security.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Método não permitido.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$userId = (int)($_SESSION['user_id'] ?? 0);
if ($userId <= 0) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Sessão expirada. Entre novamente.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$csrfToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
if (!securityValidateCsrfToken(is_string($csrfToken) ? $csrfToken : null, 'theme_preferences_csrf')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Solicitação inválida. Atualize a página.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$contentType = strtolower(trim(explode(';', (string)($_SERVER['CONTENT_TYPE'] ?? ''), 2)[0]));
if ($contentType !== 'application/json') {
    http_response_code(415);
    echo json_encode(['success' => false, 'error' => 'Formato de solicitação não suportado.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$payload = json_decode((string)file_get_contents('php://input'), true);
$theme = is_array($payload) && is_string($payload['theme'] ?? null) ? $payload['theme'] : '';
if (!in_array($theme, ['colorido', 'claro', 'escuro'], true)) {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => 'Tema selecionado inválido.'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $conn = intranetDatabase();
} catch (mysqli_sql_exception $exception) {
    error_log('Theme preference database connection failed: ' . $exception->getMessage());
    http_response_code(503);
    echo json_encode(['success' => false, 'error' => 'Não foi possível salvar o tema agora.'], JSON_UNESCAPED_UNICODE);
    exit;
}
if ($conn->connect_error) {
    error_log('Theme preference database connection failed: ' . $conn->connect_error);
    http_response_code(503);
    echo json_encode(['success' => false, 'error' => 'Não foi possível salvar o tema agora.'], JSON_UNESCAPED_UNICODE);
    exit;
}
$conn->set_charset('utf8mb4');

try {
    rhThemePersistPreference($conn, $userId, $theme);
} catch (Throwable $exception) {
    error_log('Theme preference update failed for user ' . $userId . ': ' . $exception->getMessage());
    $conn->close();
    http_response_code(503);
    echo json_encode(['success' => false, 'error' => 'Não foi possível salvar o tema. A migração de preferências pode estar pendente.'], JSON_UNESCAPED_UNICODE);
    exit;
}
$conn->close();

if ($theme === 'colorido') {
    unset($_SESSION['ui_theme']);
} else {
    $_SESSION['ui_theme'] = $theme;
}

echo json_encode(['success' => true, 'theme' => $theme], JSON_UNESCAPED_UNICODE);
