<?php

declare(strict_types=1);

const EMPLOYEE_SOURCE_PRIMARY = 1;
const EMPLOYEE_SOURCE_SECONDARY = 2;

function getEmployeeSourceFileMetadata(string $path): array
{
    if (!is_file($path) || !is_readable($path)) {
        throw new RuntimeException('O arquivo da fonte de funcionários não está acessível para leitura.');
    }

    $size = filesize($path);
    $modified = filemtime($path);
    if ($size === false || $size <= 0 || $modified === false) {
        throw new RuntimeException('Não foi possível identificar o tamanho e a data do arquivo da fonte de funcionários.');
    }

    return [
        'path' => $path,
        'name' => basename($path),
        'size' => $size,
        'modified' => $modified,
    ];
}

function employeeSourceFilesNeedingScan(?array $lastScan, array $sourceFiles): array
{
    $columns = [
        'Principal' => [
            'path' => 'primary_path',
            'size' => 'primary_size',
            'modified' => 'primary_modified',
        ],
        'Complementar' => [
            'path' => 'secondary_path',
            'size' => 'secondary_size',
            'modified' => 'secondary_modified',
        ],
        'Principal desligados' => [
            'path' => 'primary_terminated_path',
            'size' => 'primary_terminated_size',
            'modified' => 'primary_terminated_modified',
        ],
    ];
    $changedSources = [];
    foreach ($sourceFiles as $source => $metadata) {
        if (!isset($columns[$source])) {
            throw new InvalidArgumentException('Fonte de cadastro desconhecida.');
        }

        $sourceColumns = $columns[$source];
        $scanData = $lastScan ?? [];
        $legacyColumns = $source === 'Complementar'
            ? [
                'path' => 'arquivo_path',
                'size' => 'arquivo_tamanho',
                'modified' => 'arquivo_modificado',
            ]
            : [];
        $storedPath = $scanData[$sourceColumns['path']]
            ?? $scanData[$legacyColumns['path'] ?? '']
            ?? '';
        $storedSize = $scanData[$sourceColumns['size']]
            ?? $scanData[$legacyColumns['size'] ?? '']
            ?? -1;
        $storedModified = $scanData[$sourceColumns['modified']]
            ?? $scanData[$legacyColumns['modified'] ?? '']
            ?? -1;
        if ($lastScan === null
            || (string)$storedPath !== (string)($metadata['path'] ?? '')
            || (int)$storedSize !== (int)($metadata['size'] ?? -2)
            || (int)$storedModified !== (int)($metadata['modified'] ?? -2)
        ) {
            $changedSources[] = $source;
        }
    }

    return $changedSources;
}

function employeeSourceId(string $source): int
{
    return match ($source) {
        'Principal' => EMPLOYEE_SOURCE_PRIMARY,
        'Complementar' => EMPLOYEE_SOURCE_SECONDARY,
        default => throw new InvalidArgumentException('Fonte de cadastro desconhecida.'),
    };
}

function employeeSourceTakesPrecedence(int $candidateSourceId, int $currentSourceId): bool
{
    return $candidateSourceId === EMPLOYEE_SOURCE_PRIMARY
        && $currentSourceId === EMPLOYEE_SOURCE_SECONDARY;
}

function normalizeEmployeeSourceMatricula(string $matricula): string
{
    return mb_strtoupper(trim($matricula), 'UTF-8');
}

function shouldPromoteUserToPrimaryMatricula(
    int $sourceId,
    string $userCpf,
    string $sourceCpf,
    string $currentMatricula,
    string $sourceMatricula
): bool {
    $normalizedUserCpf = preg_replace('/\D+/', '', $userCpf) ?? '';
    $normalizedSourceCpf = preg_replace('/\D+/', '', $sourceCpf) ?? '';

    return $sourceId === EMPLOYEE_SOURCE_PRIMARY
        && $normalizedUserCpf !== ''
        && $normalizedUserCpf === $normalizedSourceCpf
        && trim($sourceMatricula) !== ''
        && normalizeEmployeeSourceMatricula($currentMatricula)
            !== normalizeEmployeeSourceMatricula($sourceMatricula);
}

function employeeSourceMatriculaIndex(array ...$sources): array
{
    $matriculas = [];
    foreach ($sources as $employees) {
        foreach ($employees as $employee) {
            $matricula = normalizeEmployeeSourceMatricula((string)($employee['matricula'] ?? ''));
            if ($matricula !== '') {
                $matriculas[$matricula] = true;
            }
        }
    }

    return $matriculas;
}

function findActiveEmployeeUsersMissingFromSources(array $users, array $sourceMatriculas): array
{
    return array_values(array_filter(
        $users,
        static function (array $user) use ($sourceMatriculas): bool {
            $matricula = normalizeEmployeeSourceMatricula((string)($user['matricula'] ?? ''));
            return (int)($user['ativo'] ?? 0) === 1
                && (int)($user['funcionario'] ?? 0) === 1
                && ($matricula === '' || !isset($sourceMatriculas[$matricula]));
        }
    ));
}

function findActiveUsersForTerminatedMatricula(array $users, string $matricula): array
{
    $matriculaKey = normalizeEmployeeSourceMatricula($matricula);
    if ($matriculaKey === '') {
        return [];
    }

    return array_values(array_filter(
        $users,
        static fn(array $user): bool => (int)($user['ativo'] ?? 0) === 1
            && (int)($user['funcionario'] ?? 0) === 1
            && normalizeEmployeeSourceMatricula((string)($user['matricula'] ?? '')) === $matriculaKey
    ));
}

function employeeSourcePendingId(array $pending): int
{
    $sourceId = (int)($pending['rh_fonte_id'] ?? 0);
    if (in_array($sourceId, [EMPLOYEE_SOURCE_PRIMARY, EMPLOYEE_SOURCE_SECONDARY], true)) {
        return $sourceId;
    }

    return str_starts_with((string)($pending['origem'] ?? ''), 'Complementar | ')
        ? EMPLOYEE_SOURCE_SECONDARY
        : EMPLOYEE_SOURCE_PRIMARY;
}

/**
 * @return array{record: array|null, superseded: bool}
 */
function selectEmployeeSourcePendingRecord(array $pendingRecords, int $sourceId, string $matricula): array
{
    if (!in_array($sourceId, [EMPLOYEE_SOURCE_PRIMARY, EMPLOYEE_SOURCE_SECONDARY], true)) {
        throw new InvalidArgumentException('Fonte de cadastro desconhecida.');
    }

    $principalRecord = null;
    $exactSourceRecord = null;
    $sameSourceRecord = null;
    $otherSourceRecord = null;
    foreach ($pendingRecords as $pending) {
        $pendingSourceId = employeeSourcePendingId($pending);
        if ($pendingSourceId === EMPLOYEE_SOURCE_PRIMARY && $principalRecord === null) {
            $principalRecord = $pending;
        }
        if ($pendingSourceId === $sourceId) {
            if ((string)($pending['rh_matricula'] ?? '') === $matricula) {
                $exactSourceRecord ??= $pending;
            }
            $sameSourceRecord ??= $pending;
        } elseif ($pendingSourceId !== EMPLOYEE_SOURCE_PRIMARY) {
            $otherSourceRecord ??= $pending;
        }
    }

    if (
        $principalRecord !== null
        && employeeSourceTakesPrecedence(EMPLOYEE_SOURCE_PRIMARY, $sourceId)
    ) {
        return ['record' => null, 'superseded' => true];
    }
    if ($exactSourceRecord !== null) {
        return ['record' => $exactSourceRecord, 'superseded' => false];
    }
    if ($sameSourceRecord !== null) {
        return ['record' => $sameSourceRecord, 'superseded' => false];
    }
    if (
        $otherSourceRecord !== null
        && employeeSourceTakesPrecedence(
            $sourceId,
            employeeSourcePendingId($otherSourceRecord)
        )
    ) {
        return ['record' => $otherSourceRecord, 'superseded' => false];
    }

    return ['record' => null, 'superseded' => false];
}

function employeeSourceLogin(string $matricula, int $sourceId): string
{
    $login = rhStaffLogin($matricula);
    if ($login === '') {
        return '';
    }

    if ($sourceId === EMPLOYEE_SOURCE_SECONDARY) {
        $login = 'SRC2-' . $login;
    } elseif ($sourceId !== EMPLOYEE_SOURCE_PRIMARY) {
        throw new InvalidArgumentException('Fonte de cadastro desconhecida.');
    }

    return $login;
}

function ensureEmployeeSourceTables(mysqli $conn): bool
{
    $statements = [
        "CREATE TABLE IF NOT EXISTS fontes_cadastro (
            id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
            codigo VARCHAR(20) NOT NULL UNIQUE,
            nome VARCHAR(100) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS usuarios_fontes_cadastro (
            fonte_id TINYINT UNSIGNED NOT NULL,
            matricula VARCHAR(100) NOT NULL,
            usuario_id INT NOT NULL,
            cpf VARCHAR(11) NULL,
            criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (fonte_id, matricula),
            KEY idx_usuario_fontes_cadastro_usuario (usuario_id),
            KEY idx_usuario_fontes_cadastro_cpf (fonte_id, cpf),
            CONSTRAINT fk_usuario_fontes_cadastro_fonte
                FOREIGN KEY (fonte_id) REFERENCES fontes_cadastro (id),
            CONSTRAINT fk_usuario_fontes_cadastro_usuario
                FOREIGN KEY (usuario_id) REFERENCES usuarios (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ];

    foreach ($statements as $statement) {
        if (!$conn->query($statement)) {
            error_log('Could not create employee source tables: ' . $conn->error);
            return false;
        }
    }

    $addressColumn = $conn->query("SHOW COLUMNS FROM usuarios_fontes_cadastro LIKE 'endereco'");
    if (!$addressColumn) {
        error_log('Could not prepare employee source address storage: ' . $conn->error);
        return false;
    }
    $hasAddressColumn = $addressColumn->num_rows > 0;
    $addressColumn->free();
    if (!$hasAddressColumn && !$conn->query('ALTER TABLE usuarios_fontes_cadastro ADD COLUMN endereco VARCHAR(500) NULL')) {
        error_log('Could not add employee source address storage: ' . $conn->error);
        return false;
    }

    if (!$conn->query("UPDATE fontes_cadastro SET codigo='PRIMARY', nome='Fonte principal' WHERE id=1")
        || !$conn->query("UPDATE fontes_cadastro SET codigo='SECONDARY', nome='Fonte complementar' WHERE id=2")
        || !$conn->query("INSERT IGNORE INTO fontes_cadastro (id, codigo, nome) VALUES
            (1, 'PRIMARY', 'Fonte principal'),
            (2, 'SECONDARY', 'Fonte complementar')")) {
        error_log('Could not seed employee sources: ' . $conn->error);
        return false;
    }

    $result = $conn->query("SELECT id, codigo FROM fontes_cadastro WHERE id IN (1, 2)");
    if (!$result) {
        error_log('Could not verify employee source IDs: ' . $conn->error);
        return false;
    }
    $sources = [];
    while ($row = $result->fetch_assoc()) {
        $sources[(int)$row['id']] = (string)$row['codigo'];
    }
    $result->free();

    if (($sources[EMPLOYEE_SOURCE_PRIMARY] ?? null) !== 'PRIMARY'
        || ($sources[EMPLOYEE_SOURCE_SECONDARY] ?? null) !== 'SECONDARY'
    ) {
        error_log('Employee source IDs 1 and 2 are reserved for the primary and secondary sources.');
        return false;
    }

    return true;
}

function linkUserToEmployeeSource(
    mysqli $conn,
    int $sourceId,
    string $matricula,
    string $cpf,
    int $userId,
    string $address = ''
): bool {
    if (!in_array($sourceId, [EMPLOYEE_SOURCE_PRIMARY, EMPLOYEE_SOURCE_SECONDARY], true)
        || $matricula === ''
        || $userId <= 0
    ) {
        throw new InvalidArgumentException('Dados incompletos para vincular funcionário à fonte.');
    }

    $findLink = $conn->prepare('SELECT usuario_id, cpf FROM usuarios_fontes_cadastro WHERE fonte_id = ? AND matricula = ? LIMIT 1 FOR UPDATE');
    if (!$findLink) {
        throw new RuntimeException('Falha ao preparar a consulta do vínculo da matrícula por fonte.');
    }
    $findLink->bind_param('is', $sourceId, $matricula);
    if (!$findLink->execute()) {
        $findLink->close();
        throw new RuntimeException('Falha ao consultar o vínculo da matrícula por fonte.');
    }
    $existingLink = $findLink->get_result()->fetch_assoc();
    $findLink->close();
    if ($existingLink && (int)$existingLink['usuario_id'] !== $userId) {
        return false;
    }
    $existingCpf = preg_replace('/\D+/', '', (string)($existingLink['cpf'] ?? '')) ?? '';
    if ($existingCpf !== '' && $cpf !== '' && $existingCpf !== $cpf) {
        return false;
    }

    $saveLink = $conn->prepare("INSERT INTO usuarios_fontes_cadastro (fonte_id, matricula, usuario_id, cpf, endereco)
        VALUES (?, ?, ?, NULLIF(?, ''), NULLIF(?, ''))
        ON DUPLICATE KEY UPDATE
            cpf=COALESCE(cpf, NULLIF(VALUES(cpf), '')),
            endereco=COALESCE(NULLIF(VALUES(endereco), ''), endereco),
            atualizado_em=CURRENT_TIMESTAMP");
    if (!$saveLink) {
        throw new RuntimeException('Falha ao preparar o vínculo do funcionário à fonte.');
    }
    $saveLink->bind_param('isiss', $sourceId, $matricula, $userId, $cpf, $address);
    $saved = $saveLink->execute();
    $saveLink->close();
    if (!$saved) {
        throw new RuntimeException('Falha ao salvar o vínculo do funcionário à fonte.');
    }

    return true;
}
