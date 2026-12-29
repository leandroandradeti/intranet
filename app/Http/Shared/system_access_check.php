<?php

declare(strict_types=1);

session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
require_once APP_ROOT . '/app/Http/Shared/check_session_timeout.php';

$systemKey = (string)($_GET['system_key'] ?? '');
$knownSystemKeys = [
    'chamados_ti',
    'conferencia_expedicao',
    'inv_programacao',
    'ppc_monitor',
    'solicitacao_rh',
    'welcome_board',
];

if (!in_array($systemKey, $knownSystemKeys, true)) {
    http_response_code(400);
    echo json_encode(['allowed' => false]);
    exit;
}

$userId = (int)($_SESSION['user_id'] ?? 0);
if ($userId <= 0) {
    http_response_code(401);
    echo json_encode(['allowed' => false]);
    exit;
}

require_once APP_ROOT . '/includes/SystemAccess.php';
$conn = intranetDatabase();
if ($conn->connect_error || !ensureSystemAccessSchema($conn)) {
    http_response_code(503);
    echo json_encode(['allowed' => false]);
    exit;
}

$stmt = $conn->prepare('SELECT id FROM usuarios WHERE id = ? AND ativo = 1 LIMIT 1');
if (!$stmt) {
    $conn->close();
    http_response_code(503);
    echo json_encode(['allowed' => false]);
    exit;
}
$stmt->bind_param('i', $userId);
$stmt->execute();
$activeUser = $stmt->get_result()->fetch_assoc();
$stmt->close();
$accessMap = $activeUser ? loadUserSystemAccessMap($conn, $userId) : null;
$conn->close();

$allowed = $accessMap !== null && userCanAccessSystem($accessMap, $systemKey);
http_response_code($allowed ? 200 : ($activeUser ? 403 : 401));
echo json_encode(['allowed' => $allowed]);