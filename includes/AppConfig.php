<?php

declare(strict_types=1);

function appLoadEnvFile(string $path): void
{
    if (!is_file($path)) {
        return;
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lines)) {
        return;
    }

    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }
        [$name, $value] = array_map('trim', explode('=', $line, 2));
        if ($name !== '' && getenv($name) === false) {
            $value = trim($value, "\"'");
            putenv($name . '=' . $value);
            $_ENV[$name] = $value;
        }
    }
}

function appEnv(string $name, string $default = ''): string
{
    $value = getenv($name);
    return $value === false || $value === '' ? $default : $value;
}

function appIsLocalEnvironment(): bool
{
    $configured = strtolower(appEnv('APP_ENV', ''));
    if ($configured !== '') {
        return in_array($configured, ['local', 'dev', 'development', 'testing'], true);
    }

    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? ''));
    return $host === 'localhost' || str_starts_with($host, 'localhost:')
        || str_starts_with($host, '127.0.0.1')
        || str_starts_with($host, '[::1]');
}

function appBaseUrl(): string
{
    $configured = rtrim(appEnv('APP_BASE_URL'), '/');
    if ($configured !== '') {
        return $configured;
    }

    $https = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
        || (int)($_SERVER['SERVER_PORT'] ?? 0) === 443;
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    $scriptName = (string)($_SERVER['SCRIPT_NAME'] ?? '');
    $basePath = preg_replace('#/public/[^/]+\.php$#', '', $scriptName);
    if ($basePath === null) {
        $basePath = '';
    }
    return ($https ? 'https://' : 'http://') . $host . rtrim($basePath, '/');
}

function intranetDbConfig(): array
{
    return [
        'host' => appEnv('DB_HOST', '127.0.0.1'),
        'user' => appEnv('DB_USER'),
        'password' => appEnv('DB_PASS', ''),
        'database' => appEnv('DB_NAME', 'intranet'),
        'port' => (int)appEnv('DB_PORT', '3306'),
    ];
}

function intranetDatabase(): mysqli
{
    $config = intranetDbConfig();
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $connection = new mysqli(
        $config['host'],
        $config['user'],
        $config['password'],
        $config['database'],
        $config['port']
    );
    $connection->set_charset('utf8mb4');
    return $connection;
}
