<?php

declare(strict_types=1);

require_once __DIR__ . '/SystemAccess.php';

function isDashboardItUser(array $user): bool
{
    $department = implode(' ', array_filter([
        (string)($user['departamento_codigo'] ?? ''),
        (string)($user['departamento_nome'] ?? ''),
        (string)($user['setor'] ?? ''),
    ]));

    return preg_match('/(^|[^A-Z0-9])T\\.?I\\.?([^A-Z0-9]|$)/i', $department) === 1
        || preg_match('/TECNOLOGIA|INFORM[AÁ]TICA/i', $department) === 1;
}

function canViewDashboardSystemStatus(array $user): bool
{
    $department = implode(' ', array_filter([
        (string)($user['departamento_codigo'] ?? ''),
        (string)($user['departamento_nome'] ?? ''),
    ]));

    return (int)($user['nivel'] ?? 0) === 5
        || preg_match('/(^|[^A-Z0-9])T\\.?I\\.?([^A-Z0-9]|$)/i', $department) === 1
        || preg_match('/TECNOLOGIA|INFORM[AÁ]TICA/i', $department) === 1;
}

function formatDashboardSystemName(string $name): string
{
    $name = trim($name);
    if ($name === '' || preg_match('/\p{Ll}/u', $name) === 1) {
        return $name;
    }

    $uppercaseToLowercase = [
        'Á' => 'á', 'À' => 'à', 'Â' => 'â', 'Ã' => 'ã',
        'É' => 'é', 'Ê' => 'ê', 'Í' => 'í',
        'Ó' => 'ó', 'Ô' => 'ô', 'Õ' => 'õ',
        'Ú' => 'ú', 'Ü' => 'ü', 'Ç' => 'ç',
    ];
    $lowercaseToUppercase = array_flip($uppercaseToLowercase);
    $lowercaseName = strtolower(strtr($name, $uppercaseToLowercase));
    $displayName = preg_replace_callback(
        '/(^|[\s-])([\p{L}])/u',
        static function (array $match) use ($lowercaseToUppercase): string {
            return $match[1] . strtr(strtoupper($match[2]), $lowercaseToUppercase);
        },
        $lowercaseName
    ) ?? $lowercaseName;
    $displayName = preg_replace_callback(
        '/\b(da|de|do|das|dos|e)\b/i',
        static fn(array $match): string => strtolower($match[0]),
        $displayName
    ) ?? $displayName;

    foreach (['PPC', 'RH', 'TI', 'PCP', 'ERP'] as $acronym) {
        $displayName = preg_replace('/\b' . preg_quote($acronym, '/') . '\b/iu', $acronym, $displayName) ?? $displayName;
    }

    return $displayName;
}

function ensureDashboardAnnouncementsSchema(mysqli $conn): bool
{
    if (!$conn->query("CREATE TABLE IF NOT EXISTS dashboard_comunicados (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        titulo VARCHAR(150) NOT NULL,
        conteudo TEXT NOT NULL,
        anexos_json LONGTEXT NULL,
        tipo VARCHAR(20) NOT NULL DEFAULT 'comunicado',
        destaque TINYINT(1) NOT NULL DEFAULT 0,
        ativo TINYINT(1) NOT NULL DEFAULT 1,
        criado_por INT NOT NULL,
        criado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        atualizado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_dashboard_comunicados_ativo (ativo, criado_em)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci")) {
        return false;
    }

    $columns = $conn->query("SHOW COLUMNS FROM dashboard_comunicados LIKE 'anexos_json'");
    if (!$columns) {
        error_log('Could not inspect dashboard announcement attachment schema: ' . $conn->error);
        return false;
    }
    if ($columns->num_rows === 0 && !$conn->query('ALTER TABLE dashboard_comunicados ADD COLUMN anexos_json LONGTEXT NULL')) {
        error_log('Could not add dashboard announcement attachment column: ' . $conn->error);
        return false;
    }

    return true;
}

function decodeDashboardAnnouncementAttachments(?string $attachmentsJson): array
{
    if ($attachmentsJson === null || $attachmentsJson === '') {
        return [];
    }

    $attachments = json_decode($attachmentsJson, true);
    if (!is_array($attachments)) {
        return [];
    }

    $allowedMimeTypes = dashboardAnnouncementAllowedMimeTypes();
    return array_values(array_filter($attachments, static function ($attachment) use ($allowedMimeTypes): bool {
        if (!is_array($attachment)
            || !isset($attachment['name'], $attachment['stored_name'], $attachment['mime'], $attachment['size'])
            || !is_string($attachment['name'])
            || !is_string($attachment['stored_name'])
            || !is_string($attachment['mime'])
            || preg_match('/^[a-f0-9]{32}\.[a-z0-9]{1,8}$/i', $attachment['stored_name']) !== 1
            || !is_numeric($attachment['size'])
            || (int)$attachment['size'] <= 0
        ) {
            return false;
        }

        $extension = strtolower(pathinfo($attachment['stored_name'], PATHINFO_EXTENSION));
        return isset($allowedMimeTypes[$extension]) && in_array($attachment['mime'], $allowedMimeTypes[$extension], true);
    }));
}

function dashboardAnnouncementAllowedMimeTypes(): array
{
    return [
        'pdf' => ['application/pdf'],
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png'],
        'webp' => ['image/webp'],
        'doc' => ['application/msword', 'application/octet-stream', 'application/x-ole-storage'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'],
        'xls' => ['application/vnd.ms-excel', 'application/octet-stream', 'application/x-ole-storage'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream'],
        'ppt' => ['application/vnd.ms-powerpoint', 'application/octet-stream', 'application/x-ole-storage'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip', 'application/octet-stream'],
    ];
}

function isDashboardAnnouncementPreviewable(array $attachment): bool
{
    return in_array($attachment['mime'] ?? '', ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'], true);
}

function dashboardAnnouncementIniBytes(string $setting): int
{
    $value = trim((string)ini_get($setting));
    if ($value === '') {
        return 0;
    }

    $unit = strtolower(substr($value, -1));
    $bytes = (int)$value;
    return match ($unit) {
        'g' => $bytes * 1024 * 1024 * 1024,
        'm' => $bytes * 1024 * 1024,
        'k' => $bytes * 1024,
        default => $bytes,
    };
}

function dashboardAnnouncementUploadLimits(): array
{
    $configuredFileLimit = dashboardAnnouncementIniBytes('upload_max_filesize');
    $configuredPostLimit = dashboardAnnouncementIniBytes('post_max_size');
    $maxFileSize = min(10 * 1024 * 1024, $configuredFileLimit > 0 ? $configuredFileLimit : 10 * 1024 * 1024);
    $maxTotalSize = min(
        5 * $maxFileSize,
        $configuredPostLimit > 1024 * 1024 ? $configuredPostLimit - 1024 * 1024 : $configuredPostLimit
    );

    return [
        'max_files' => 5,
        'max_file_size' => max(1, $maxFileSize),
        'max_total_size' => max(1, $maxTotalSize),
    ];
}

function dashboardAnnouncementFileSignatureMatches(string $path, string $extension): bool
{
    $handle = fopen($path, 'rb');
    if ($handle === false) {
        return false;
    }
    $header = fread($handle, 12);
    fclose($handle);
    if (!is_string($header)) {
        return false;
    }

    return match ($extension) {
        'pdf' => str_starts_with($header, '%PDF-'),
        'jpg', 'jpeg' => str_starts_with($header, "\xFF\xD8\xFF"),
        'png' => str_starts_with($header, "\x89PNG\r\n\x1A\n"),
        'webp' => strlen($header) >= 12 && substr($header, 0, 4) === 'RIFF' && substr($header, 8, 4) === 'WEBP',
        'doc', 'xls', 'ppt' => str_starts_with($header, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1"),
        'docx', 'xlsx', 'pptx' => str_starts_with($header, "PK\x03\x04"),
        default => false,
    };
}

function storeDashboardAnnouncementAttachment(array $upload, string $uploadDirectory, string &$error): ?array
{
    $error = '';
    if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $error = match ((int)($upload['error'] ?? UPLOAD_ERR_NO_FILE)) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Um dos anexos excede o limite permitido pelo servidor.',
            UPLOAD_ERR_PARTIAL => 'Um dos anexos foi recebido apenas parcialmente. Tente novamente.',
            UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE => 'O servidor não conseguiu armazenar temporariamente um anexo.',
            UPLOAD_ERR_EXTENSION => 'O servidor bloqueou o envio de um anexo.',
            default => 'Não foi possível receber um dos anexos.',
        };
        return null;
    }

    $temporaryPath = (string)($upload['tmp_name'] ?? '');
    $fileSize = (int)($upload['size'] ?? 0);
    if ($temporaryPath === '' || !is_uploaded_file($temporaryPath)) {
        $error = 'O arquivo enviado não pôde ser validado.';
        return null;
    }
    $uploadLimits = dashboardAnnouncementUploadLimits();
    $actualFileSize = filesize($temporaryPath);
    if ($fileSize <= 0 || $actualFileSize === false || $fileSize !== $actualFileSize
        || $fileSize > $uploadLimits['max_file_size']
    ) {
        $error = 'Cada anexo deve ter no máximo ' . number_format($uploadLimits['max_file_size'] / 1048576, 2, ',', '.') . ' MB conforme o limite configurado no servidor.';
        return null;
    }

    $originalName = str_replace('\\', '/', (string)($upload['name'] ?? ''));
    $originalName = basename($originalName);
    $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    $allowedTypes = dashboardAnnouncementAllowedMimeTypes();
    if (!isset($allowedTypes[$extension])) {
        $error = 'Tipo de arquivo não permitido. Use PDF, imagem ou arquivo Office.';
        return null;
    }
    if (!dashboardAnnouncementFileSignatureMatches($temporaryPath, $extension)) {
        $error = 'O conteúdo de um anexo não corresponde a um dos formatos permitidos.';
        return null;
    }

    $expectedMimeTypes = $allowedTypes[$extension];
    $mimeType = $expectedMimeTypes[0];
    if (class_exists('finfo')) {
        $fileInfo = new finfo(FILEINFO_MIME_TYPE);
        $detectedMime = $fileInfo->file($temporaryPath);
        if (!is_string($detectedMime) || !in_array($detectedMime, $expectedMimeTypes, true)) {
            $error = 'O conteúdo de um anexo não corresponde ao tipo de arquivo informado.';
            return null;
        }
        if (!in_array($detectedMime, ['application/zip', 'application/octet-stream', 'application/x-ole-storage'], true)) {
            $mimeType = $detectedMime;
        }
    }

    if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0750, true) && !is_dir($uploadDirectory)) {
        $error = 'Não foi possível preparar o armazenamento de anexos.';
        return null;
    }

    $storedName = bin2hex(random_bytes(16)) . '.' . $extension;
    $destination = $uploadDirectory . DIRECTORY_SEPARATOR . $storedName;
    if (!move_uploaded_file($temporaryPath, $destination)) {
        $error = 'Não foi possível salvar um anexo no servidor.';
        return null;
    }

    $displayName = preg_replace('/[\x00-\x1F\x7F]/u', '', $originalName);
    if (!is_string($displayName) || $displayName === '') {
        $displayName = 'anexo.' . $extension;
    }
    if (function_exists('mb_strcut')) {
        $displayName = mb_strcut($displayName, 0, 240, 'UTF-8');
    } else {
        $displayName = substr($displayName, 0, 240);
    }

    return [
        'name' => $displayName,
        'stored_name' => $storedName,
        'mime' => $mimeType,
        'size' => $fileSize,
    ];
}

function ensureDashboardManualStatusSchema(mysqli $conn): bool
{
    foreach ([
        'status_manual' => 'VARCHAR(20) NULL DEFAULT NULL',
        'status_observacao' => 'VARCHAR(255) NULL DEFAULT NULL',
    ] as $column => $definition) {
        $columns = $conn->query("SHOW COLUMNS FROM sistemas_dashboard LIKE '" . $column . "'");
        if (!$columns) {
            return false;
        }
        if ($columns->num_rows === 0 && !$conn->query('ALTER TABLE sistemas_dashboard ADD COLUMN ' . $column . ' ' . $definition)) {
            return false;
        }
    }

    return true;
}

function isDashboardHealthUrlSupported(string $url): bool
{
    $parts = parse_url(trim($url));
    if (!is_array($parts)
        || strtolower((string)($parts['scheme'] ?? '')) !== 'http'
        || strtolower((string)($parts['host'] ?? '')) !== '127.0.0.1'
    ) {
        return false;
    }

    $port = (int)($parts['port'] ?? 80);
    return in_array($port, [80, 3000, 3003, 3060, 4000, 5000, 8050], true);
}

function classifyDashboardServiceStatus(?int $httpStatus, float $latencyMs): string
{
    if ($httpStatus === null || $httpStatus >= 500 || $httpStatus < 200) {
        return 'indisponivel';
    }

    if ($httpStatus >= 400 || $latencyMs > 500) {
        return 'instavel';
    }

    return 'operacional';
}

function applyDashboardManualStatus(array $automaticStatus, ?string $manualStatus): array
{
    $validManualStatuses = ['operacional', 'instavel', 'indisponivel'];
    $isManual = in_array($manualStatus, $validManualStatuses, true);

    return array_merge($automaticStatus, [
        'automatic_status' => $automaticStatus['status'],
        'status' => $isManual ? $manualStatus : $automaticStatus['status'],
        'is_manual' => $isManual,
    ]);
}

function requestDashboardHttpStatus(string $url, float &$latencyMs): ?int
{
    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => 0.7,
            'ignore_errors' => true,
            'follow_location' => 0,
            'max_redirects' => 0,
            'header' => "Range: bytes=0-0\r\nConnection: close\r\n",
        ],
    ]);

    $warning = null;
    $startedAt = microtime(true);
    set_error_handler(
        static function (int $severity, string $message) use (&$warning): bool {
            $warning = $message;
            return true;
        },
        E_WARNING
    );
    try {
        $stream = fopen($url, 'rb', false, $context);
        $headers = $http_response_header ?? [];
    } finally {
        restore_error_handler();
    }
    $latencyMs = (microtime(true) - $startedAt) * 1000;

    if (is_resource($stream)) {
        fclose($stream);
    } elseif ($warning === null) {
        error_log('Dashboard health check failed without a stream warning.');
    }

    foreach ($headers as $header) {
        if (preg_match('/^HTTP\/\S+\s+(\d{3})\b/i', $header, $matches)) {
            return (int)$matches[1];
        }
    }

    return null;
}

function getDashboardServiceStatuses(array $systems): array
{
    $cache = $_SESSION['dashboard_service_checks'] ?? [];
    $statuses = [];
    $now = time();

    foreach ($systems as $system) {
        $id = (int)$system['id'];
        $cached = $cache[$id] ?? null;
        if (is_array($cached) && isset($cached['checked_epoch']) && $now - (int)$cached['checked_epoch'] < 30) {
            $statuses[$id] = $cached;
            continue;
        }

        $url = (string)$system['url'];
        if (!isDashboardHealthUrlSupported($url)) {
            $statuses[$id] = [
                'status' => 'nao_configurado',
                'http_status' => null,
                'latency_ms' => null,
                'checked_at' => null,
                'checked_epoch' => $now,
            ];
            continue;
        }

        $latencyMs = 0.0;
        $httpStatus = requestDashboardHttpStatus($url, $latencyMs);
        $statuses[$id] = [
            'status' => classifyDashboardServiceStatus($httpStatus, $latencyMs),
            'http_status' => $httpStatus,
            'latency_ms' => (int)round($latencyMs),
            'checked_at' => date('Y-m-d H:i:s'),
            'checked_epoch' => $now,
        ];
    }

    $_SESSION['dashboard_service_checks'] = $statuses;
    return $statuses;
}

function queryDashboardCount(mysqli $conn, string $query, string $source): ?int
{
    $result = $conn->query($query);
    if (!$result) {
        error_log('Dashboard indicator query failed for ' . $source . ': ' . $conn->error);
        return null;
    }

    $row = $result->fetch_assoc();
    $result->free();
    return isset($row['total']) ? (int)$row['total'] : null;
}

function loadDashboardRhIndicators(mysqli $conn): ?array
{
    $pending = queryDashboardCount(
        $conn,
        "SELECT
            (SELECT COUNT(*) FROM solicitacoes_horas_extras
                WHERE LOWER(TRIM(status)) IN ('pendente', 'pende', 'pendente_supervisor', 'pendente_rh', 'aguardando_rh', 'aprovado_supervisor')
                    AND LOWER(TRIM(status)) NOT IN ('aprovado', 'aprovado_rh', 'concluido', 'processado_rh', 'rejeitado', 'cancelado', 'finalizado', 'finalizada')) +
            (SELECT COUNT(*) FROM justificativas_falta
                WHERE LOWER(COALESCE(NULLIF(TRIM(status), ''), 'pendente_supervisor')) IN ('pendente', 'pende', 'pendente_supervisor', 'pendente_rh', 'pendente_admin', 'pendente_administrativo', 'aguardando_administrativo', 'aguardando_rh', 'aprovado_supervisor')
                    AND LOWER(COALESCE(NULLIF(TRIM(status), ''), 'pendente_supervisor')) NOT IN ('aprovado', 'aprovado_rh', 'concluido', 'processado_rh', 'rejeitado', 'cancelado', 'finalizado', 'finalizada')) +
            (SELECT COUNT(*) FROM solicitacoes_servico_externo
                WHERE LOWER(TRIM(status)) IN ('pendente', 'pende', 'pendente_supervisor', 'pendente_rh', 'pendente_admin', 'pendente_administrativo', 'aguardando_administrativo', 'aguardando_rh', 'aprovado_supervisor')
                    AND LOWER(TRIM(status)) NOT IN ('aprovado', 'aprovado_rh', 'concluido', 'processado_rh', 'rejeitado', 'cancelado', 'finalizado', 'finalizada')) +
            (SELECT COUNT(*) FROM troca_turno
                WHERE LOWER(TRIM(status)) IN ('pendente', 'pende', 'pendente_supervisor', 'pendente_rh', 'pendente_admin', 'pendente_administrativo', 'aguardando_administrativo', 'aguardando_rh', 'aprovado_supervisor')
                    AND LOWER(TRIM(status)) NOT IN ('aprovado', 'aprovado_rh', 'concluido', 'processado_rh', 'rejeitado', 'cancelado', 'finalizado', 'finalizada'))
            AS total",
        'solicitacoes RH pendentes'
    );
    return $pending === null ? null : ['rh_pending' => $pending];
}
