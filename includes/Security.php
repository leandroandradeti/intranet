<?php

function securityCsrfToken(string $name = 'csrf_token'): string
{
    if (!isset($_SESSION[$name]) || !is_string($_SESSION[$name]) || $_SESSION[$name] === '') {
        $_SESSION[$name] = bin2hex(random_bytes(32));
    }

    return $_SESSION[$name];
}

function securityValidateCsrfToken(?string $submitted, string $name = 'csrf_token'): bool
{
    $expected = $_SESSION[$name] ?? null;

    return is_string($expected)
        && $expected !== ''
        && is_string($submitted)
        && $submitted !== ''
        && hash_equals($expected, $submitted);
}

function securityRejectInvalidCsrf(): void
{
    http_response_code(403);
    header('Cache-Control: no-store, private');

    $acceptsJson = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');
    $isJsonPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET'
        && str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json');

    if ($acceptsJson || $isJsonPost) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => 'Solicitacao invalida. Atualize a pagina e tente novamente.'], JSON_UNESCAPED_UNICODE);
    } else {
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Solicitacao invalida. Atualize a pagina e tente novamente.';
    }

    exit();
}

function securityEsc(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
