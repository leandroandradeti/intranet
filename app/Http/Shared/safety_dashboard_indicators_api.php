<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Sessão não autenticada.'], JSON_UNESCAPED_UNICODE);
    exit();
}

echo json_encode([
    'success' => true,
    'pending' => 2,
    'byStatus' => [
        'draft' => 1,
        'in_progress' => 1,
    ],
    'generatedAt' => (new DateTimeImmutable('now'))->format(DATE_ATOM),
], JSON_UNESCAPED_UNICODE);
