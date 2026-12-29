<?php

declare(strict_types=1);

function writeDailyLog(
    string $type,
    string $description,
    string $result = 'OK',
    ?string $user = null
): bool {
    $applicationRoot = defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__);
    $timezone = new DateTimeZone('America/Sao_Paulo');
    $now = new DateTimeImmutable('now', $timezone);
    $directory = $applicationRoot . DIRECTORY_SEPARATOR . 'logs'
        . DIRECTORY_SEPARATOR . $now->format('Y')
        . DIRECTORY_SEPARATOR . $now->format('m')
        . DIRECTORY_SEPARATOR . $now->format('d');

    if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
        error_log('Daily log directory could not be created: ' . $directory);
        return false;
    }

    if ($user === null) {
        $sessionUser = $_SESSION['nome'] ?? $_SESSION['login'] ?? null;
        $user = is_scalar($sessionUser) ? (string)$sessionUser : '';
    }

    $fields = [
        strtoupper($type),
        $user !== '' ? 'Usuário: ' . $user : 'Usuário: N/D',
        'Ação: ' . $description,
        'Resultado: ' . $result,
    ];
    $fields = array_map('dailyLogCleanField', $fields);
    $line = '[' . $now->format('Y-m-d H:i:s') . '] [' . array_shift($fields) . '] '
        . implode(' | ', $fields) . PHP_EOL;
    $path = $directory . DIRECTORY_SEPARATOR . 'log.txt';
    $file = @fopen($path, 'ab');
    if ($file === false) {
        error_log('Daily log file could not be opened: ' . $path);
        return false;
    }

    if (!@flock($file, LOCK_EX)) {
        fclose($file);
        error_log('Daily log file could not be locked: ' . $path);
        return false;
    }

    $written = @fwrite($file, $line);
    $flushed = $written === strlen($line) && @fflush($file);
    flock($file, LOCK_UN);
    fclose($file);

    if (!$flushed) {
        error_log('Daily log entry could not be written completely: ' . $path);
        return false;
    }

    return true;
}

function dailyLogCleanField(string $value): string
{
    if (!mb_check_encoding($value, 'UTF-8')) {
        $value = mb_convert_encoding($value, 'UTF-8', 'UTF-8');
    }

    $value = preg_replace('/[\r\n\t]+/', ' ', $value) ?? '';
    $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value) ?? '';

    return trim($value);
}

function dailyLogHandlePhpError(int $severity, string $message, string $file, int $line): bool
{
    if (!(error_reporting() & $severity)) {
        return false;
    }

    $type = in_array($severity, [E_WARNING, E_USER_WARNING, E_NOTICE, E_USER_NOTICE, E_DEPRECATED, E_USER_DEPRECATED], true)
        ? 'WARNING'
        : 'ERROR';
    writeDailyLog($type, $message . ' (' . $file . ':' . $line . ')', 'FALHA');

    return false;
}

function dailyLogHandleShutdown(): void
{
    $error = error_get_last();
    if ($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        writeDailyLog(
            'ERROR',
            $error['message'] . ' (' . $error['file'] . ':' . $error['line'] . ')',
            'FALHA'
        );
    }

    if (PHP_SAPI !== 'cli') {
        $requestPath = parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $requestPath = is_string($requestPath) ? $requestPath : '/';
        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $status = http_response_code();
        $status = is_int($status) && $status > 0 ? $status : 200;
        writeDailyLog(
            'REQUEST',
            $method . ' ' . $requestPath,
            $status . ($status >= 400 ? ' FALHA' : ' OK')
        );
    }
}
