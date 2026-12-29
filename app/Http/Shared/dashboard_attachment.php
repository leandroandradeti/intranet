<?php

declare(strict_types=1);

session_start();
require_once APP_ROOT . '/app/Http/Shared/check_session_timeout.php';
require_once APP_ROOT . '/includes/Dashboard.php';

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    exit('Autenticação necessária.');
}

$announcementId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
$storedName = (string)($_GET['file'] ?? '');
if (!$announcementId || preg_match('/^[a-f0-9]{32}\.[a-z0-9]{1,8}$/i', $storedName) !== 1) {
    http_response_code(404);
    exit('Anexo não encontrado.');
}

$conn = intranetDatabase();
if ($conn->connect_error) {
    error_log('Dashboard attachment database connection failed: ' . $conn->connect_error);
    http_response_code(503);
    exit('Anexo indisponível.');
}
$conn->set_charset('utf8mb4');

$stmt = $conn->prepare('SELECT anexos_json FROM dashboard_comunicados WHERE id = ? AND ativo = 1 LIMIT 1');
if (!$stmt) {
    error_log('Dashboard attachment query could not be prepared: ' . $conn->error);
    $conn->close();
    http_response_code(503);
    exit('Anexo indisponível.');
}
$stmt->bind_param('i', $announcementId);
if (!$stmt->execute()) {
    error_log('Dashboard attachment query failed: ' . $stmt->error);
    $stmt->close();
    $conn->close();
    http_response_code(503);
    exit('Anexo indisponível.');
}
$stmt->bind_result($attachmentsJson);
$found = $stmt->fetch();
$stmt->close();
$conn->close();

$attachment = null;
if ($found) {
    foreach (decodeDashboardAnnouncementAttachments($attachmentsJson) as $candidate) {
        if (hash_equals($candidate['stored_name'], $storedName)) {
            $attachment = $candidate;
            break;
        }
    }
}
if ($attachment === null) {
    http_response_code(404);
    exit('Anexo não encontrado.');
}

$storageDirectory = APP_ROOT . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'dashboard_comunicados';
$directoryPath = realpath($storageDirectory);
$filePath = realpath($storageDirectory . DIRECTORY_SEPARATOR . $storedName);
if ($directoryPath === false || $filePath === false
    || !is_file($filePath)
    || strncasecmp($filePath, $directoryPath . DIRECTORY_SEPARATOR, strlen($directoryPath) + 1) !== 0
) {
    error_log('Dashboard announcement attachment is missing or outside its storage directory: ' . $storedName);
    http_response_code(404);
    exit('Anexo não encontrado.');
}

$safeName = str_replace(["\r", "\n", '"', '\\'], '_', $attachment['name']);
$previewRequested = filter_input(INPUT_GET, 'preview', FILTER_VALIDATE_BOOLEAN);
$serveInline = $previewRequested && isDashboardAnnouncementPreviewable($attachment);
header('Content-Type: ' . $attachment['mime']);
header('Content-Length: ' . (string)filesize($filePath));
header('Content-Disposition: ' . ($serveInline ? 'inline' : 'attachment') . '; filename="' . $safeName . '"; filename*=UTF-8\'\'' . rawurlencode($attachment['name']));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, max-age=0');
readfile($filePath);
