<?php

declare(strict_types=1);

function ensureApprovalDepartmentAccessSchema(mysqli $conn): bool
{
    $settings = $conn->query(
        'CREATE TABLE IF NOT EXISTS approval_user_department_settings (
            user_id INT NOT NULL PRIMARY KEY,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );
    if (!$settings) {
        return false;
    }

    $departments = $conn->query(
        'CREATE TABLE IF NOT EXISTS approval_user_departments (
            user_id INT NOT NULL,
            department_id INT NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (user_id, department_id),
            KEY idx_approval_user_departments_department (department_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );
    if (!$departments) {
        return false;
    }

    return (bool)$conn->query(
        'CREATE TABLE IF NOT EXISTS approval_user_stages (
            user_id INT NOT NULL,
            stage VARCHAR(30) NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (user_id, stage),
            KEY idx_approval_user_stages_stage (stage)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );
}

function loadApprovalStages(mysqli $conn, int $userId): array
{
    $stmt = $conn->prepare('SELECT stage FROM approval_user_stages WHERE user_id = ? ORDER BY stage');
    if (!$stmt) {
        throw new RuntimeException('Não foi possível carregar as etapas de aprovação: ' . $conn->error);
    }
    $stmt->bind_param('i', $userId);
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Não foi possível carregar as etapas de aprovação: ' . $error);
    }

    $result = $stmt->get_result();
    $stages = [];
    while ($row = $result->fetch_assoc()) {
        $stages[] = (string)$row['stage'];
    }
    $stmt->close();
    return $stages;
}

function loadApprovalDepartmentIds(mysqli $conn, int $userId, array $user): array
{
    $configured = $conn->prepare('SELECT user_id FROM approval_user_department_settings WHERE user_id = ? LIMIT 1');
    if (!$configured) {
        throw new RuntimeException('Não foi possível verificar a configuração de departamentos de aprovação: ' . $conn->error);
    }
    $configured->bind_param('i', $userId);
    if (!$configured->execute()) {
        $error = $configured->error;
        $configured->close();
        throw new RuntimeException('Não foi possível carregar a configuração de departamentos de aprovação: ' . $error);
    }
    $hasConfiguration = $configured->get_result()->num_rows > 0;
    $configured->close();

    if ($hasConfiguration) {
        $stmt = $conn->prepare('SELECT department_id FROM approval_user_departments WHERE user_id = ? ORDER BY department_id');
        if (!$stmt) {
            throw new RuntimeException('Não foi possível carregar os departamentos autorizados: ' . $conn->error);
        }
        $stmt->bind_param('i', $userId);
        if (!$stmt->execute()) {
            $error = $stmt->error;
            $stmt->close();
            throw new RuntimeException('Não foi possível carregar os departamentos autorizados: ' . $error);
        }
        $result = $stmt->get_result();
        $departmentIds = [];
        while ($row = $result->fetch_assoc()) {
            $departmentIds[] = (int)$row['department_id'];
        }
        $stmt->close();
        return $departmentIds;
    }

    return [];
}

function saveApprovalDepartmentAssignments(mysqli $conn, int $userId, array $departmentIds): bool
{
    $departmentIds = array_values(array_unique(array_filter(
        array_map('intval', $departmentIds),
        static fn(int $departmentId): bool => $departmentId > 0
    )));

    if (!$conn->begin_transaction()) {
        return false;
    }

    $settings = $conn->prepare(
        'INSERT INTO approval_user_department_settings (user_id) VALUES (?)
         ON DUPLICATE KEY UPDATE updated_at = CURRENT_TIMESTAMP'
    );
    if (!$settings) {
        $conn->rollback();
        return false;
    }
    $settings->bind_param('i', $userId);
    if (!$settings->execute()) {
        $settings->close();
        $conn->rollback();
        return false;
    }
    $settings->close();

    $delete = $conn->prepare('DELETE FROM approval_user_departments WHERE user_id = ?');
    if (!$delete) {
        $conn->rollback();
        return false;
    }
    $delete->bind_param('i', $userId);
    if (!$delete->execute()) {
        $delete->close();
        $conn->rollback();
        return false;
    }
    $delete->close();

    if ($departmentIds) {
        $insert = $conn->prepare('INSERT INTO approval_user_departments (user_id, department_id) VALUES (?, ?)');
        if (!$insert) {
            $conn->rollback();
            return false;
        }
        foreach ($departmentIds as $departmentId) {
            $insert->bind_param('ii', $userId, $departmentId);
            if (!$insert->execute()) {
                $insert->close();
                $conn->rollback();
                return false;
            }
        }
        $insert->close();
    }

    return $conn->commit();
}

function saveApprovalConfiguration(mysqli $conn, int $userId, array $stages, array $departmentIds): bool
{
    $validStages = ['supervisor', 'administrativo'];
    $stages = array_values(array_unique(array_filter(
        $stages,
        static fn($stage): bool => is_string($stage) && in_array($stage, $validStages, true)
    )));
    $departmentIds = array_values(array_unique(array_filter(
        array_map('intval', $departmentIds),
        static fn(int $departmentId): bool => $departmentId > 0
    )));

    if (!$conn->begin_transaction()) {
        return false;
    }

    if (!saveApprovalConfigurationWithinTransaction($conn, $userId, $stages, $departmentIds)) {
        $conn->rollback();
        return false;
    }

    return $conn->commit();
}

function saveApprovalConfigurationWithinTransaction(mysqli $conn, int $userId, array $stages, array $departmentIds): bool
{
    $validStages = ['supervisor', 'administrativo'];
    $stages = array_values(array_unique(array_filter(
        $stages,
        static fn($stage): bool => is_string($stage) && in_array($stage, $validStages, true)
    )));
    $departmentIds = array_values(array_unique(array_filter(
        array_map('intval', $departmentIds),
        static fn(int $departmentId): bool => $departmentId > 0
    )));

    if (!saveApprovalDepartmentAssignmentsWithinTransaction($conn, $userId, $departmentIds)) {
        return false;
    }

    $delete = $conn->prepare('DELETE FROM approval_user_stages WHERE user_id = ?');
    if (!$delete) {
        return false;
    }
    $delete->bind_param('i', $userId);
    if (!$delete->execute()) {
        $delete->close();
        return false;
    }
    $delete->close();

    if ($stages !== []) {
        $insert = $conn->prepare('INSERT INTO approval_user_stages (user_id, stage) VALUES (?, ?)');
        if (!$insert) {
            return false;
        }
        foreach ($stages as $stage) {
            $insert->bind_param('is', $userId, $stage);
            if (!$insert->execute()) {
                $insert->close();
                return false;
            }
        }
        $insert->close();
    }

    return true;
}

function saveApprovalDepartmentAssignmentsWithinTransaction(mysqli $conn, int $userId, array $departmentIds): bool
{
    $settings = $conn->prepare(
        'INSERT INTO approval_user_department_settings (user_id) VALUES (?)
         ON DUPLICATE KEY UPDATE updated_at = CURRENT_TIMESTAMP'
    );
    if (!$settings) {
        return false;
    }
    $settings->bind_param('i', $userId);
    if (!$settings->execute()) {
        $settings->close();
        return false;
    }
    $settings->close();

    $delete = $conn->prepare('DELETE FROM approval_user_departments WHERE user_id = ?');
    if (!$delete) {
        return false;
    }
    $delete->bind_param('i', $userId);
    if (!$delete->execute()) {
        $delete->close();
        return false;
    }
    $delete->close();

    if ($departmentIds !== []) {
        $insert = $conn->prepare('INSERT INTO approval_user_departments (user_id, department_id) VALUES (?, ?)');
        if (!$insert) {
            return false;
        }
        foreach ($departmentIds as $departmentId) {
            $insert->bind_param('ii', $userId, $departmentId);
            if (!$insert->execute()) {
                $insert->close();
                return false;
            }
        }
        $insert->close();
    }

    return true;
}

function approvalMirrorDatabaseName(): string
{
    if (!defined('APP_ROOT')) {
        return '';
    }

    $databaseConfig = dirname(APP_ROOT) . '/rh/config/database.php';
    if (!is_file($databaseConfig)) {
        error_log('RH database configuration is unavailable for approval persistence.');
        return '';
    }

    try {
        require_once $databaseConfig;
    } catch (Throwable $exception) {
        error_log('RH database configuration could not be loaded: ' . $exception->getMessage());
        return '';
    }

    $databaseName = defined('RH_DB_NAME') ? trim((string)RH_DB_NAME) : '';
    return preg_match('/\A[a-zA-Z0-9_$-]+\z/', $databaseName) === 1 ? $databaseName : '';
}

function saveApprovalConfigurationAcrossDatabases(mysqli $conn, int $userId, array $stages, array $departmentIds): bool
{
    $currentDatabaseResult = $conn->query('SELECT DATABASE() AS database_name');
    $currentDatabase = $currentDatabaseResult
        ? (string)($currentDatabaseResult->fetch_assoc()['database_name'] ?? '')
        : '';
    if ($currentDatabase === '') {
        error_log('Could not determine the current database for approval persistence.');
        return false;
    }

    $mirrorDatabase = approvalMirrorDatabaseName();
    if ($mirrorDatabase === '') {
        return false;
    }
    if ($mirrorDatabase === $currentDatabase) {
        return saveApprovalConfiguration($conn, $userId, $stages, $departmentIds);
    }

    if (!ensureApprovalDepartmentAccessSchema($conn)) {
        error_log('Approval schema is unavailable in ' . $currentDatabase . ': ' . $conn->error);
        return false;
    }
    if (!$conn->select_db($mirrorDatabase)) {
        error_log('Could not select RH approval database ' . $mirrorDatabase . ': ' . $conn->error);
        return false;
    }
    $mirrorSchemaReady = ensureApprovalDepartmentAccessSchema($conn);
    $primarySchemaRestored = $conn->select_db($currentDatabase);
    if (!$mirrorSchemaReady || !$primarySchemaRestored) {
        error_log('Could not prepare both approval schemas: ' . $conn->error);
        return false;
    }

    if (!$conn->begin_transaction()) {
        error_log('Could not start cross-database approval transaction: ' . $conn->error);
        return false;
    }

    $primarySaved = saveApprovalConfigurationWithinTransaction($conn, $userId, $stages, $departmentIds);
    $mirrorSaved = $primarySaved
        && $conn->select_db($mirrorDatabase)
        && saveApprovalConfigurationWithinTransaction($conn, $userId, $stages, $departmentIds);
    $primarySchemaRestored = $conn->select_db($currentDatabase);
    if (!$primarySaved || !$mirrorSaved || !$primarySchemaRestored) {
        $conn->rollback();
        $conn->select_db($currentDatabase);
        error_log('Could not persist approval configuration to both databases: ' . $conn->error);
        return false;
    }

    if (!$conn->commit()) {
        $conn->rollback();
        error_log('Could not commit cross-database approval transaction: ' . $conn->error);
        return false;
    }

    return true;
}
