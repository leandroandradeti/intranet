<?php

declare(strict_types=1);

function inferDashboardSystemKey(string $url, int $systemId): string
{
    $parts = parse_url(trim($url));
    $path = strtolower(rtrim((string)($parts['path'] ?? ''), '/'));
    $port = (int)($parts['port'] ?? 0);

    if (str_contains('/' . ltrim($path, '/'), '/chamados/login.php')) {
        return 'chamados_ti';
    }
    if ($port === 3060) {
        return 'conferencia_expedicao';
    }
    if ($port === 5000) {
        return 'inv_programacao';
    }
    if ($port === 8050) {
        return 'ppc_monitor';
    }
    if (str_ends_with($path, '/modulo_rh.php')) {
        return 'solicitacao_rh';
    }
    if ($port === 4000 && str_ends_with($path, '/config')) {
        return 'welcome_board';
    }

    return 'system_' . $systemId;
}

function ensureSystemAccessSchema(mysqli $conn): bool
{
    $created = $conn->query("CREATE TABLE IF NOT EXISTS sistemas_dashboard (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        nome VARCHAR(120) NOT NULL,
        descricao VARCHAR(255) NOT NULL,
        url VARCHAR(500) NOT NULL,
        icone VARCHAR(20) NOT NULL DEFAULT '🔗',
        criado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        atualizado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (!$created) {
        return false;
    }

    $column = $conn->query("SHOW COLUMNS FROM sistemas_dashboard LIKE 'access_key'");
    if (!$column) {
        return false;
    }
    if ($column->num_rows === 0 && !$conn->query('ALTER TABLE sistemas_dashboard ADD COLUMN access_key VARCHAR(100) DEFAULT NULL')) {
        return false;
    }

    $systems = $conn->query('SELECT id, url, access_key FROM sistemas_dashboard ORDER BY id');
    if (!$systems) {
        return false;
    }
    $update = $conn->prepare('UPDATE sistemas_dashboard SET access_key = ? WHERE id = ?');
    if (!$update) {
        $systems->free();
        return false;
    }

    $usedKeys = [];
    while ($system = $systems->fetch_assoc()) {
        $systemId = (int)$system['id'];
        $key = trim((string)($system['access_key'] ?? ''));
        if ($key === '' || isset($usedKeys[$key])) {
            $key = inferDashboardSystemKey((string)$system['url'], $systemId);
            if (isset($usedKeys[$key])) {
                $key = 'system_' . $systemId;
            }
            $update->bind_param('si', $key, $systemId);
            if (!$update->execute()) {
                $update->close();
                $systems->free();
                return false;
            }
        }
        $usedKeys[$key] = true;
    }
    $update->close();
    $systems->free();

    $index = $conn->query("SHOW INDEX FROM sistemas_dashboard WHERE Key_name = 'ux_sistemas_dashboard_access_key'");
    if (!$index) {
        return false;
    }
    if ($index->num_rows === 0 && !$conn->query('ALTER TABLE sistemas_dashboard ADD UNIQUE INDEX ux_sistemas_dashboard_access_key (access_key)')) {
        return false;
    }

    $accessTableReady = (bool)$conn->query("CREATE TABLE IF NOT EXISTS usuario_sistema_acessos (
        user_id INT NOT NULL,
        system_key VARCHAR(100) NOT NULL,
        allowed TINYINT(1) NOT NULL DEFAULT 0,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (user_id, system_key),
        KEY idx_usuario_sistema_acessos_system (system_key)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (!$accessTableReady) {
        return false;
    }

    $migrationTableReady = (bool)$conn->query("CREATE TABLE IF NOT EXISTS usuario_sistema_migracoes (
        migration_key VARCHAR(100) NOT NULL,
        applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (migration_key)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (!$migrationTableReady) {
        error_log('Dashboard system access migrations could not be initialized: ' . $conn->error);
        return false;
    }

    $labMigration = $conn->query("SELECT migration_key
        FROM usuario_sistema_migracoes
        WHERE migration_key = 'revoke_lab_access_v1'
        LIMIT 1");
    if (!$labMigration) {
        error_log('Dashboard LAB access migration status could not be loaded: ' . $conn->error);
        return false;
    }
    $labMigrationApplied = $labMigration->num_rows > 0;
    $labMigration->free();
    if (!$labMigrationApplied) {
        if (!$conn->begin_transaction()) {
            error_log('Dashboard LAB access migration transaction could not be started: ' . $conn->error);
            return false;
        }

        $claimedMigration = $conn->query("INSERT IGNORE INTO usuario_sistema_migracoes (migration_key)
            VALUES ('revoke_lab_access_v1')");
        if (!$claimedMigration) {
            error_log('Dashboard LAB access migration could not be recorded: ' . $conn->error);
            $conn->rollback();
            return false;
        }
        $shouldRevokeLabAccess = $conn->affected_rows === 1;
        if ($shouldRevokeLabAccess && !$conn->query("UPDATE usuario_sistema_acessos AS usa
            INNER JOIN sistemas_dashboard AS sd ON sd.access_key = usa.system_key
            SET usa.allowed = 0
            WHERE LOWER(TRIM(sd.nome)) = 'lab' AND usa.allowed <> 0")) {
            error_log('Dashboard LAB access could not be revoked: ' . $conn->error);
            $conn->rollback();
            return false;
        }
        if (!$conn->commit()) {
            error_log('Dashboard LAB access migration could not be committed: ' . $conn->error);
            $conn->rollback();
            return false;
        }
    }

    $favoritesTableReady = (bool)$conn->query("CREATE TABLE IF NOT EXISTS usuario_sistema_favoritos (
        user_id INT NOT NULL,
        system_id INT UNSIGNED NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (user_id, system_id),
        KEY idx_usuario_sistema_favoritos_system (system_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (!$favoritesTableReady) {
        error_log('Dashboard favorite storage could not be initialized: ' . $conn->error);
    }

    return true;
}

function loadUserSystemAccessMap(mysqli $conn, int $userId): ?array
{
    $stmt = $conn->prepare('SELECT system_key, allowed FROM usuario_sistema_acessos WHERE user_id = ?');
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('i', $userId);
    if (!$stmt->execute()) {
        $stmt->close();
        return null;
    }

    $result = $stmt->get_result();
    $access = [];
    while ($row = $result->fetch_assoc()) {
        $access[(string)$row['system_key']] = (bool)$row['allowed'];
    }
    $stmt->close();
    return $access;
}

function defaultSystemAccess(string $systemKey): bool
{
    return in_array($systemKey, ['chamados_ti', 'solicitacao_rh'], true);
}

function userCanAccessSystem(array $accessMap, string $systemKey): bool
{
    return $accessMap[$systemKey] ?? defaultSystemAccess($systemKey);
}

function loadUserSystemFavorites(mysqli $conn, int $userId): ?array
{
    $stmt = $conn->prepare('SELECT system_id FROM usuario_sistema_favoritos WHERE user_id = ?');
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('i', $userId);
    if (!$stmt->execute()) {
        $stmt->close();
        return null;
    }

    $result = $stmt->get_result();
    $favorites = [];
    while ($row = $result->fetch_assoc()) {
        $favorites[] = (string)(int)$row['system_id'];
    }
    $stmt->close();
    return $favorites;
}

function setUserSystemFavorite(mysqli $conn, int $userId, int $systemId, bool $isFavorite): bool
{
    $systemStmt = $conn->prepare('SELECT access_key FROM sistemas_dashboard WHERE id = ? LIMIT 1');
    if (!$systemStmt) {
        return false;
    }
    $systemStmt->bind_param('i', $systemId);
    if (!$systemStmt->execute()) {
        $systemStmt->close();
        return false;
    }
    $system = $systemStmt->get_result()->fetch_assoc();
    $systemStmt->close();
    if (!$system) {
        return false;
    }

    $accessMap = loadUserSystemAccessMap($conn, $userId);
    if ($accessMap === null || !userCanAccessSystem($accessMap, (string)$system['access_key'])) {
        return false;
    }

    if ($isFavorite) {
        $stmt = $conn->prepare('INSERT INTO usuario_sistema_favoritos (user_id, system_id) VALUES (?, ?)
            ON DUPLICATE KEY UPDATE system_id = VALUES(system_id)');
    } else {
        $stmt = $conn->prepare('DELETE FROM usuario_sistema_favoritos WHERE user_id = ? AND system_id = ?');
    }
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('ii', $userId, $systemId);
    $saved = $stmt->execute();
    $stmt->close();
    return $saved;
}

function saveUserSystemFavorites(mysqli $conn, int $userId, array $systemIds): bool
{
    $accessMap = loadUserSystemAccessMap($conn, $userId);
    if ($accessMap === null || !$conn->begin_transaction()) {
        return false;
    }

    $delete = $conn->prepare('DELETE FROM usuario_sistema_favoritos WHERE user_id = ?');
    $lookup = $conn->prepare('SELECT access_key FROM sistemas_dashboard WHERE id = ? LIMIT 1');
    $insert = $conn->prepare('INSERT INTO usuario_sistema_favoritos (user_id, system_id) VALUES (?, ?)');
    if (!$delete || !$lookup || !$insert) {
        if ($delete) {
            $delete->close();
        }
        if ($lookup) {
            $lookup->close();
        }
        if ($insert) {
            $insert->close();
        }
        $conn->rollback();
        return false;
    }

    $delete->bind_param('i', $userId);
    $saved = $delete->execute();
    $scalarIds = array_values(array_filter($systemIds, 'is_scalar'));
    $uniqueIds = array_values(array_unique(array_filter(array_map('intval', $scalarIds), static fn(int $id): bool => $id > 0)));
    foreach ($uniqueIds as $systemId) {
        if (!$saved) {
            break;
        }
        $lookup->bind_param('i', $systemId);
        if (!$lookup->execute()) {
            $saved = false;
            break;
        }
        $system = $lookup->get_result()->fetch_assoc();
        if (!$system || !userCanAccessSystem($accessMap, (string)$system['access_key'])) {
            continue;
        }
        $insert->bind_param('ii', $userId, $systemId);
        $saved = $insert->execute();
    }

    $delete->close();
    $lookup->close();
    $insert->close();
    if (!$saved) {
        $conn->rollback();
        return false;
    }
    return $conn->commit();
}

function saveUserSystemAccess(mysqli $conn, int $userId, array $submittedAccess): bool
{
    $systems = $conn->query('SELECT access_key FROM sistemas_dashboard ORDER BY id');
    if (!$systems) {
        return false;
    }

    $delete = $conn->prepare('DELETE FROM usuario_sistema_acessos WHERE user_id = ?');
    $insert = $conn->prepare('INSERT INTO usuario_sistema_acessos (user_id, system_key, allowed) VALUES (?, ?, ?)');
    if (!$delete || !$insert) {
        $systems->free();
        if ($delete) {
            $delete->close();
        }
        if ($insert) {
            $insert->close();
        }
        return false;
    }

    $delete->bind_param('i', $userId);
    if (!$delete->execute()) {
        $systems->free();
        $delete->close();
        $insert->close();
        return false;
    }

    while ($system = $systems->fetch_assoc()) {
        $systemKey = (string)$system['access_key'];
        $allowed = isset($submittedAccess[$systemKey]) && (string)$submittedAccess[$systemKey] === '1' ? 1 : 0;
        $insert->bind_param('isi', $userId, $systemKey, $allowed);
        if (!$insert->execute()) {
            $systems->free();
            $delete->close();
            $insert->close();
            return false;
        }
    }

    $systems->free();
    $delete->close();
    $insert->close();
    return true;
}