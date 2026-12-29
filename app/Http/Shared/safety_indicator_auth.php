<?php

declare(strict_types=1);

function buildSafetyIndicatorCookieHeader(array $cookies): ?string
{
    $sessionId = $cookies['safety_sid'] ?? null;
    if (!is_string($sessionId) || preg_match('/\A[A-Za-z0-9,-]{16,256}\z/', $sessionId) !== 1) {
        return null;
    }

    return 'Cookie: safety_sid=' . $sessionId . "\r\n";
}
