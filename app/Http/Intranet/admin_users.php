<?php
require_once(APP_ROOT . '/includes/SystemAccess.php');
require_once(APP_ROOT . '/includes/Authorization.php');
require_once(APP_ROOT . '/includes/ApprovalDepartments.php');
require_once(APP_ROOT . '/includes/RhStaffCsv.php');
require_once(APP_ROOT . '/includes/EmployeeSource.php');
$employeeSourceReferenceMode = isEmployeeSourceReferenceMode();
$principalStaffCsvPath = appEnv('PRIMARY_STAFF_CSV_PATH');
$principalTerminatedStaffCsvPath = appEnv('PRIMARY_TERMINATED_STAFF_CSV_PATH');
$secondaryStaffDirectory = appEnv('SECONDARY_STAFF_DIRECTORY');
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, private, max-age=0');
header('Pragma: no-cache');

// Autenticação
if (!isset($_SESSION['user_id'])) {
    header('Location: intranet_login.php');
    exit();
}
require_once APP_ROOT . '/app/Http/Shared/check_session_timeout.php';

$currentAdminUser = ['nivel' => (int)($_SESSION['nivel'] ?? 0)];
$authorizationConn = intranetDatabase();
if (!$authorizationConn->connect_error) {
    $authorizationStmt = $authorizationConn->prepare('SELECT nivel, permissions FROM usuarios WHERE id = ? AND ativo = 1 LIMIT 1');
    if ($authorizationStmt) {
        $sessionUserId = (int)$_SESSION['user_id'];
        $authorizationStmt->bind_param('i', $sessionUserId);
        if ($authorizationStmt->execute()) {
            $currentAdminUser = $authorizationStmt->get_result()->fetch_assoc() ?: $currentAdminUser;
        }
        $authorizationStmt->close();
    }
    $authorizationConn->close();
}

if (!canAccessUserAdministration($currentAdminUser)) {
    header('Location: index.php');
    exit();
}

function normalizeUtf8($value)
{
    if ($value === null) {
        return '';
    }

    if (!is_string($value)) {
        $value = (string)$value;
    }

    if ($value === '') {
        return '';
    }

    if (!mb_check_encoding($value, 'UTF-8')) {
        $value = @mb_convert_encoding($value, 'UTF-8', ['UTF-8', 'ISO-8859-1', 'Windows-1252']);
    }

    return $value;
}

function e($value, $fallback = '')
{
    return htmlspecialchars(normalizeUtf8($value ?? $fallback), ENT_QUOTES, 'UTF-8');
}

// Função auxiliar para exibir o nome do nível
function getNivelNomeLocal($nivel)
{
    switch ((int)$nivel) {
        case 5:
            return 'Administrador';
        case 7:
            return 'Administrativo';
        case 4:
            return 'Supervisor';
        case 6:
            return 'RH';
        case 3:
            return 'Líder';
        case 2:
            return 'Funcionário';
        default:
            return 'Usuário';
    }
}

// Função auxiliar para exibir ícone do nível (copiada do dashboard)
function getNivelIconLocal($nivel)
{
    switch ((int)$nivel) {
        case 5:
            return "👨‍💼";
        case 4:
            return "⚖️";
        case 6:
            return "⚖️";
        case 7:
            return "🗂️";
        case 3:
            return "👷";
        case 2:
            return "👤";
        default:
            return "👤";
    }
}

function userInitials($name)
{
    $parts = preg_split('/\s+/', trim((string)$name), -1, PREG_SPLIT_NO_EMPTY);
    if (!$parts) return 'U';
    $initials = strtoupper(substr($parts[0], 0, 1));
    if (count($parts) > 1) $initials .= strtoupper(substr($parts[count($parts) - 1], 0, 1));
    return $initials;
}

function getCsrfToken()
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function validateCsrfToken($token)
{
    return is_string($token) && !empty($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
}

function getAllowedPermissionsStructure()
{
    return [
        'horas_extras' => ['access', 'create', 'approve', 'cancel'],
        'justificativa' => ['access', 'create', 'approve', 'cancel'],
        'troca_turno' => ['access', 'create', 'approve', 'cancel'],
        'servico_externo' => ['access', 'create', 'approve', 'cancel'],
        'consultar' => ['access'],
        'relatorios' => ['access'],
        'admin_users' => ['access'],
        'central' => ['access', 'approve_horas', 'approve_justificativa', 'approve_troca', 'approve_servico', 'reject', 'bulk_approve'],
    ];
}

function sanitizePermissionsArray($value)
{
    $allowed = getAllowedPermissionsStructure();
    $normalized = [];

    if (!is_array($value)) {
        return [];
    }

    foreach ($value as $module => $actions) {
        if (!isset($allowed[$module]) || !is_array($actions)) {
            continue;
        }

        foreach ($actions as $actionKey => $actionValue) {
            if (!in_array($actionKey, $allowed[$module], true)) {
                continue;
            }

            $preserveExplicitAccess = $actionValue === '0'
                && $actionKey === 'access'
                && in_array($module, ['consultar', 'central', 'relatorios', 'admin_users'], true);
            $preserveRhModuleDenial = in_array($module, ['horas_extras', 'justificativa', 'troca_turno', 'servico_externo'], true)
                && in_array($actionValue, [false, 0, '0'], true);
            if (($actionValue === false || $actionValue === null || $actionValue === '' || $actionValue === '0') && !$preserveExplicitAccess && !$preserveRhModuleDenial) {
                continue;
            }

            $normalized[$module][$actionKey] = $actionValue === true ? '1' : (string)$actionValue;
        }
    }

    return $normalized;
}

function sanitizePermissionsForLevel($value, $nivel, $sector = '', $cargo = '', $department = '')
{
    $defaultPermissions = getDefaultPermissionsForLevel($nivel);
    foreach (defaultRhModulePermissionsForUser((int)$nivel, (string)$sector, (string)$cargo, (string)$department) as $module => $actions) {
        $defaultPermissions[$module] = $actions;
    }
    if ((int)$nivel !== 5 && isRequestLeaderRole(['cargo' => (string)$cargo])) {
        $defaultPermissions['central']['access'] = '0';
        $defaultPermissions['relatorios']['access'] = '0';
    } elseif ((int)$nivel !== 5 && isRequestHrRole(['cargo' => (string)$cargo])) {
        $defaultPermissions['central']['access'] = '1';
        $defaultPermissions['relatorios']['access'] = '1';
    }

    $submittedRaw = $value;
    if (is_string($submittedRaw)) {
        $trimmed = trim($submittedRaw);
        if ($trimmed === '' || $trimmed === 'null' || $trimmed === 'NULL') {
            $submittedRaw = [];
        } else {
            $decoded = json_decode($trimmed, true);
            if (is_array($decoded)) {
                $submittedRaw = $decoded;
            } else {
                $legacy = @unserialize($trimmed);
                if (is_array($legacy)) {
                    $submittedRaw = $legacy;
                }
            }
        }
    } elseif (is_object($submittedRaw)) {
        $submittedRaw = (array)$submittedRaw;
    }

    if (!is_array($submittedRaw)) {
        $submittedRaw = [];
    }

    $submitted = normalizeUserPermissions($submittedRaw);
    $modulePresence = [];
    foreach ($submittedRaw as $module => $actions) {
        if (is_array($actions) && array_key_exists('__present', $actions)) {
            $modulePresence[$module] = true;
        }
    }

    $result = $defaultPermissions;
    foreach ($defaultPermissions as $module => $actions) {
        if (!is_array($actions)) {
            continue;
        }

        if (array_key_exists($module, $modulePresence)) {
            foreach ($actions as $actionKey => $defaultValue) {
                if (!array_key_exists($actionKey, $actions)) {
                    continue;
                }
                if ($module === 'central' && $actionKey !== 'access') {
                    continue;
                }
                $configurableAccess = $actionKey === 'access' && in_array($module, ['central', 'relatorios', 'admin_users'], true);
                if ($defaultValue === '0' && !$configurableAccess) {
                    continue;
                }

                if (isset($submitted[$module][$actionKey]) && $submitted[$module][$actionKey] !== false && $submitted[$module][$actionKey] !== null && $submitted[$module][$actionKey] !== '' && $submitted[$module][$actionKey] !== '0') {
                    $result[$module][$actionKey] = $submitted[$module][$actionKey];
                } else {
                    $result[$module][$actionKey] = '0';
                }
            }
        }
    }

    return sanitizePermissionsArray($result);
}

function normalizeUserPermissions($value)
{
    if (is_array($value)) {
        return sanitizePermissionsArray($value);
    }

    if (is_object($value)) {
        return normalizeUserPermissions((array)$value);
    }

    if (is_string($value)) {
        $trimmed = trim($value);
        if ($trimmed === '' || $trimmed === 'null' || $trimmed === 'NULL') {
            return [];
        }

        $decoded = json_decode($trimmed, true);
        if (is_array($decoded)) {
            return normalizeUserPermissions($decoded);
        }

        $legacy = @unserialize($trimmed);
        if (is_array($legacy)) {
            return normalizeUserPermissions($legacy);
        }
    }

    return [];
}

function getDefaultPermissionsForLevel($nivel)
{
    $nivel = (int)$nivel;

    if ($nivel === 7) {
        return [
            'horas_extras' => ['access' => '1', 'create' => '1'],
            'justificativa' => ['access' => '1', 'create' => '1'],
            'troca_turno' => ['access' => '1', 'create' => '1'],
            'servico_externo' => ['access' => '1', 'create' => '1'],
            'consultar' => ['access' => '1'],
            'relatorios' => ['access' => '1'],
            'admin_users' => ['access' => '0'],
            'central' => ['access' => '1']
        ];
    }

    if ($nivel === 5) {
        return [
            'horas_extras' => ['access' => '1', 'create' => '1', 'approve' => '1', 'cancel' => '1'],
            'justificativa' => ['access' => '1', 'create' => '1', 'approve' => '1', 'cancel' => '1'],
            'troca_turno' => ['access' => '1', 'create' => '1', 'approve' => '1', 'cancel' => '1'],
            'servico_externo' => ['access' => '1', 'create' => '1', 'approve' => '1', 'cancel' => '1'],
            'consultar' => ['access' => '1'],
            'relatorios' => ['access' => '1'],
            'admin_users' => ['access' => '1'],
            'central' => ['access' => '1', 'approve_horas' => '1', 'approve_justificativa' => '1', 'approve_troca' => '1', 'approve_servico' => '1', 'reject' => '1', 'bulk_approve' => '1']
        ];
    }

    if ($nivel === 4 || $nivel === 6) {
        $actions = $nivel === 4
            ? ['access' => '1', 'create' => '1', 'approve' => '1', 'cancel' => '1']
            : ['access' => '1', 'create' => '1'];
        return [
            'horas_extras' => $actions,
            'justificativa' => $actions,
            'troca_turno' => $actions,
            'servico_externo' => $actions,
            'consultar' => ['access' => '1'],
            'relatorios' => ['access' => in_array($nivel, [4, 6], true) ? '1' : '0'],
            'admin_users' => ['access' => '0'],
            'central' => ['access' => '1']
        ];
    }

    if ($nivel === 3) {
        return [
            'horas_extras' => ['access' => '1', 'create' => '1'],
            'justificativa' => ['access' => '1', 'create' => '1'],
            'troca_turno' => ['access' => '1', 'create' => '1'],
            'servico_externo' => ['access' => '1', 'create' => '1'],
            'consultar' => ['access' => '1'],
            'relatorios' => ['access' => '0'],
            'admin_users' => ['access' => '0'],
            'central' => ['access' => '0']
        ];
    }

    if ($nivel === 2) {
        return [
            'horas_extras' => ['access' => '1', 'create' => '1'],
            'justificativa' => ['access' => '1', 'create' => '1'],
            'troca_turno' => ['access' => '1', 'create' => '1'],
            'servico_externo' => ['access' => '1', 'create' => '1'],
            'consultar' => ['access' => '1'],
            'relatorios' => ['access' => '0'],
            'admin_users' => ['access' => '0'],
            'central' => ['access' => '0']
        ];
    }

    return [
        'horas_extras' => ['access' => '1'],
        'justificativa' => ['access' => '1'],
        'troca_turno' => ['access' => '1'],
        'servico_externo' => ['access' => '1'],
        'consultar' => ['access' => '1'],
        'relatorios' => ['access' => '0'],
        'admin_users' => ['access' => '0'],
        'central' => ['access' => '0']
    ];
}

function resolvePermissionsForUser($value, $nivel, $sector = '', $cargo = '', $department = '')
{
    return sanitizePermissionsForLevel($value, $nivel, $sector, $cargo, $department);
}

function loadEffectiveUserPermissions(mysqli $conn, int $userId): ?array
{
    $stmt = $conn->prepare(
        'SELECT u.permissions, u.nivel, u.setor, u.cargo, d.nome AS departamento_nome
         FROM usuarios u
         LEFT JOIN departamentos d ON d.id = u.departamento_id
         WHERE u.id = ?
         LIMIT 1'
    );
    if (!$stmt) {
        error_log('Could not prepare effective user permission lookup: ' . $conn->error);
        return null;
    }
    $stmt->bind_param('i', $userId);
    if (!$stmt->execute()) {
        error_log('Could not load effective user permissions: ' . $stmt->error);
        $stmt->close();
        return null;
    }
    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$user) {
        return null;
    }

    return resolvePermissionsForUser(
        $user['permissions'] ?? [],
        (int)$user['nivel'],
        (string)($user['setor'] ?? ''),
        (string)($user['cargo'] ?? ''),
        (string)($user['departamento_nome'] ?? '')
    );
}

function ensureInitialSupervisorApprovalColumn(mysqli $conn): bool
{
    $check = $conn->query("SHOW COLUMNS FROM usuarios LIKE 'aprovacao_inicial_configurada'");
    if (!$check) {
        return false;
    }
    if ($check->num_rows === 0
        && !$conn->query('ALTER TABLE usuarios ADD COLUMN aprovacao_inicial_configurada TINYINT(1) NOT NULL DEFAULT 0')) {
        $check->free();
        return false;
    }
    $check->free();
    return true;
}

function initializeSupervisorApprovalOnce(mysqli $conn): int
{
    if (!ensureApprovalDepartmentAccessSchema($conn) || !ensureInitialSupervisorApprovalColumn($conn)) {
        return 0;
    }

    $result = $conn->query("SELECT u.id, u.nivel, u.cargo, u.departamento_id
        FROM usuarios u
        WHERE u.ativo = 1
          AND u.nivel = 4
          AND (u.aprovacao_inicial_configurada IS NULL OR u.aprovacao_inicial_configurada = 0)");
    if (!$result) {
        return 0;
    }

    $configured = 0;
    $updateIndicator = $conn->prepare('UPDATE usuarios SET aprovacao_inicial_configurada = 1 WHERE id = ? AND (aprovacao_inicial_configurada IS NULL OR aprovacao_inicial_configurada = 0)');
    while ($user = $result->fetch_assoc()) {
        $cargo = normalizeTextKey((string)($user['cargo'] ?? ''));
        if (!str_contains($cargo, 'supervisor')) {
            continue;
        }

        $userId = (int)$user['id'];
        $settingsResult = $conn->prepare('SELECT user_id FROM approval_user_department_settings WHERE user_id = ? LIMIT 1');
        $settingsConfigured = false;
        if ($settingsResult) {
            $settingsResult->bind_param('i', $userId);
            if ($settingsResult->execute()) {
                $settingsConfigured = $settingsResult->get_result()->num_rows > 0;
            }
            $settingsResult->close();
        }

        if (!$settingsConfigured) {
            $departmentResult = $conn->prepare('SELECT department_id FROM approval_user_departments WHERE user_id = ? LIMIT 1');
            if ($departmentResult) {
                $departmentResult->bind_param('i', $userId);
                if ($departmentResult->execute()) {
                    $settingsConfigured = $departmentResult->get_result()->num_rows > 0;
                }
                $departmentResult->close();
            }
        }

        $departmentId = (int)($user['departamento_id'] ?? 0);
        if (!$settingsConfigured && $departmentId > 0) {
            if (!saveApprovalConfigurationAcrossDatabases($conn, $userId, ['supervisor'], [$departmentId])) {
                error_log('Could not initialize approval configuration in both databases for user ' . $userId . ': ' . $conn->error);
            }
        }

        if ($updateIndicator) {
            $updateIndicator->bind_param('i', $userId);
            if ($updateIndicator->execute()) {
                $configured++;
            }
        }
    }
    $result->free();
    if ($updateIndicator) {
        $updateIndicator->close();
    }
    return $configured;
}

function isFuncionarioLevel($nivel): bool
{
    return in_array((int)$nivel, [2, 3, 4, 6], true);
}

function persistPermissionsForUser($conn, $userId, $permissions, $nivel)
{
    $normalized = normalizeUserPermissions($permissions);
    $permissionsJson = json_encode($normalized, JSON_UNESCAPED_UNICODE);

    $stmt = $conn->prepare("UPDATE usuarios SET permissions = ? WHERE id = ?");
    $stmt->bind_param('si', $permissionsJson, $userId);
    $stmt->execute();
    $stmt->close();

    return $normalized;
}

function normalizeTextKey($text)
{
    $text = trim((string)$text);
    $text = mb_strtolower($text, 'UTF-8');
    $normalize = [
        'á' => 'a', 'â' => 'a', 'ã' => 'a', 'à' => 'a', 'ä' => 'a',
        'é' => 'e', 'ê' => 'e', 'è' => 'e', 'ë' => 'e',
        'í' => 'i', 'î' => 'i', 'ì' => 'i', 'ï' => 'i',
        'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ò' => 'o', 'ö' => 'o',
        'ú' => 'u', 'û' => 'u', 'ù' => 'u', 'ü' => 'u',
        'ç' => 'c', 'ñ' => 'n', 'ý' => 'y', 'ÿ' => 'y'
    ];
    return str_replace(array_keys($normalize), array_values($normalize), $text);
}

function suggestDepartmentForUser($origin, $cargo)
{
    $logisticsArea = requestEmployeeLogisticsArea(['cargo' => $cargo, 'setor' => $origin]);
    if ($logisticsArea !== null) {
        $department = $logisticsArea === 'recebimento' ? 'Recebimento' : 'Expedição';
        return ['department' => $department, 'rule' => 'Cargo ou setor identifica a área de logística'];
    }

    $text = normalizeTextKey(trim($origin . ' ' . $cargo));
    $text = preg_replace('/[^a-z0-9]+/i', ' ', $text);
    $text = trim(preg_replace('/\s+/', ' ', $text));
    $rules = [
        ['manutencao\\s+injecao', 'Manutencao Injecao', 100],
        ['manutencao\\s+industrial', 'Manutencao Industrial', 100],
        ['manutencao\\s+montagem', 'Manutencao Montagem', 100],
        ['manutencao\\s+tratamento', 'Manutencao Tratamento', 100],
        ['\\bproducao\\s+montagem\\b', 'Producao', 85],
        ['recursos\\s+humanos|\\brh\\b', 'Recursos Humanos', 90],
        ['tecnologia|\\bti\\b|informatica', 'Tecnologia da Informacao', 90],
        ['financeiro|contabil', 'Financeiro', 90],
        ['controle\\s+de\\s+qualidade|qualidade', 'Qualidade', 90],
        ['\\binjecao\\b', 'Injecao', 80],
        ['\\btratamento\\b', 'Tratamento', 80],
        ['\\bmontagem\\b', 'Montagem', 80],
        ['\\bferramentaria\\b', 'Ferramentaria', 80],
        ['\\blogistica\\b', 'Logistica', 80],
        ['juridico', 'Jurídico', 80],
        ['compras', 'Compras', 80],
        ['\\bpjm\\b', 'PJM', 80],
        ['comercial', 'Comercial', 80],
        ['treinamento', 'Centro de Treinamento', 80],
        ['seguranca', 'Seguranca do Trabalho', 80],
        ['spare\\s+parts', 'Spare Parts', 80],
        ['diretor', 'Diretores', 80],
        ['administrativo|administracao', 'Administrativo', 10],
    ];
    $matches = [];
    foreach ($rules as [$pattern, $department, $priority]) {
        if (preg_match('/' . $pattern . '/i', $text)) {
            $matches[$priority][$department] = true;
        }
    }
    if ($matches === []) {
        return ['department' => 'REVISAR', 'rule' => 'Nenhuma regra identificada'];
    }
    krsort($matches);
    $bestPriority = array_key_first($matches);
    $bestMatches = array_keys($matches[$bestPriority]);
    if (count($bestMatches) !== 1) {
        return ['department' => 'REVISAR', 'rule' => 'Conflito entre regras: ' . implode(', ', $bestMatches)];
    }
    $department = $bestMatches[0];
    return ['department' => $department, 'rule' => 'Palavra-chave "' . strtoupper($department) . '" encontrada na origem/setor/cargo'];
}

function ensureValidationTables($conn)
{
    if (!$conn->query("CREATE TABLE IF NOT EXISTS usuarios_validacao_pendencias (
        id INT AUTO_INCREMENT PRIMARY KEY,
        usuario_id INT NULL,
        status_validacao ENUM('PENDENTE','APROVADO','REJEITADO','REVISAR') NOT NULL DEFAULT 'PENDENTE',
        data_deteccao DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        data_validacao DATETIME NULL,
        usuario_validacao INT NULL,
        cargo_atual VARCHAR(255) NULL,
        cargo_sugerido VARCHAR(255) NULL,
        departamento_atual_id INT NULL,
        departamento_sugerido VARCHAR(255) NULL,
        origem VARCHAR(255) NULL,
        regra_classificacao VARCHAR(255) NULL,
        tipo_pendencia ENUM('NOVO','CORRECAO') NOT NULL DEFAULT 'NOVO',
        rh_cpf VARCHAR(11) NULL,
        rh_matricula VARCHAR(100) NULL,
        rh_nome VARCHAR(255) NULL,
        rh_email VARCHAR(100) NULL,
        rh_setor VARCHAR(255) NULL,
        rh_endereco VARCHAR(500) NULL,
        rh_data_admissao DATE NULL,
        rh_fonte_id TINYINT UNSIGNED NULL,
        UNIQUE KEY ux_validacao_usuario (usuario_id),
        KEY idx_validacao_status (status_validacao)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4")) {
        error_log('Could not create employee validation table: ' . $conn->error);
        return false;
    }
    if (!$conn->query("CREATE TABLE IF NOT EXISTS usuarios_validacao_auditoria (
        id INT AUTO_INCREMENT PRIMARY KEY,
        pendencia_id INT NOT NULL,
        usuario_id INT NOT NULL,
        administrador_id INT NOT NULL,
        departamento_anterior_id INT NULL,
        departamento_aprovado_id INT NULL,
        cargo_anterior VARCHAR(255) NULL,
        cargo_aprovado VARCHAR(255) NULL,
        regra_classificacao VARCHAR(255) NULL,
        criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_validacao_auditoria_usuario (usuario_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4")) {
        error_log('Could not create employee validation audit table: ' . $conn->error);
        return false;
    }
    if (!$conn->query("CREATE TABLE IF NOT EXISTS usuarios_validacao_source_scan (
        id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
        secondary_path VARCHAR(1000) NOT NULL,
        secondary_size BIGINT UNSIGNED NOT NULL,
        secondary_modified BIGINT UNSIGNED NOT NULL,
        primary_path VARCHAR(1000) NULL,
        primary_size BIGINT UNSIGNED NULL,
        primary_modified BIGINT UNSIGNED NULL,
        primary_terminated_path VARCHAR(1000) NULL,
        primary_terminated_size BIGINT UNSIGNED NULL,
        primary_terminated_modified BIGINT UNSIGNED NULL,
        processado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4")) {
        error_log('Could not create employee source scan state table: ' . $conn->error);
        return false;
    }
    foreach ([
        'secondary_path' => 'VARCHAR(1000) NULL',
        'secondary_size' => 'BIGINT UNSIGNED NULL',
        'secondary_modified' => 'BIGINT UNSIGNED NULL',
        'primary_path' => 'VARCHAR(1000) NULL',
        'primary_size' => 'BIGINT UNSIGNED NULL',
        'primary_modified' => 'BIGINT UNSIGNED NULL',
        'primary_terminated_path' => 'VARCHAR(1000) NULL',
        'primary_terminated_size' => 'BIGINT UNSIGNED NULL',
        'primary_terminated_modified' => 'BIGINT UNSIGNED NULL',
    ] as $column => $definition) {
        $check = $conn->query("SHOW COLUMNS FROM usuarios_validacao_source_scan LIKE '" . $conn->real_escape_string($column) . "'");
        if (!$check) {
            error_log('Could not inspect employee source scan schema: ' . $conn->error);
            return false;
        }
        if ($check->num_rows === 0
            && !$conn->query("ALTER TABLE usuarios_validacao_source_scan ADD COLUMN `$column` $definition")
        ) {
            error_log('Could not add employee source scan column ' . $column . ': ' . $conn->error);
            return false;
        }
    }
    if (!$conn->query("CREATE TABLE IF NOT EXISTS usuarios_desligamento_pendencias (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        usuario_id INT NOT NULL,
        status ENUM('PENDENTE','DESATIVADO','MANTIDO','LOCALIZADO') NOT NULL DEFAULT 'PENDENTE',
        primary_file VARCHAR(255) NOT NULL,
        secondary_file VARCHAR(255) NOT NULL,
        primary_modified DATETIME NOT NULL,
        secondary_modified DATETIME NOT NULL,
        motivo VARCHAR(255) NOT NULL DEFAULT 'Matrícula ausente das fontes ativas',
        ultima_varredura DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        resolvido_por INT NULL,
        resolvido_em DATETIME NULL,
        PRIMARY KEY (id),
        UNIQUE KEY ux_desligamento_pendencia_usuario (usuario_id),
        KEY idx_desligamento_pendencia_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4")) {
        error_log('Could not create employee offboarding review table: ' . $conn->error);
        return false;
    }
    foreach ([
        'primary_file' => "VARCHAR(255) NOT NULL DEFAULT ''",
        'secondary_file' => "VARCHAR(255) NOT NULL DEFAULT ''",
        'primary_modified' => 'DATETIME NULL',
        'secondary_modified' => 'DATETIME NULL',
    ] as $column => $definition) {
        $check = $conn->query("SHOW COLUMNS FROM usuarios_desligamento_pendencias LIKE '" . $conn->real_escape_string($column) . "'");
        if (!$check) {
            error_log('Could not inspect employee offboarding source schema: ' . $conn->error);
            return false;
        }
        $columnExists = $check->num_rows > 0;
        $check->free();
        if (!$columnExists
            && !$conn->query("ALTER TABLE usuarios_desligamento_pendencias ADD COLUMN `$column` $definition")
        ) {
            error_log('Could not add employee offboarding source column ' . $column . ': ' . $conn->error);
            return false;
        }
    }
    $offboardingReasonColumn = $conn->query("SHOW COLUMNS FROM usuarios_desligamento_pendencias LIKE 'motivo'");
    if (!$offboardingReasonColumn) {
        error_log('Could not inspect employee offboarding review schema: ' . $conn->error);
        return false;
    }
    if ($offboardingReasonColumn->num_rows === 0
        && !$conn->query("ALTER TABLE usuarios_desligamento_pendencias ADD COLUMN motivo VARCHAR(255) NOT NULL DEFAULT 'Matrícula ausente das fontes ativas'")
    ) {
        error_log('Could not add employee offboarding review reason: ' . $conn->error);
        return false;
    }

    $columns = [
        'rh_cpf' => 'VARCHAR(11) NULL',
        'rh_matricula' => 'VARCHAR(100) NULL',
        'rh_nome' => 'VARCHAR(255) NULL',
        'rh_email' => 'VARCHAR(100) NULL',
        'rh_setor' => 'VARCHAR(255) NULL',
        'rh_endereco' => 'VARCHAR(500) NULL',
        'rh_data_admissao' => 'DATE NULL',
        'rh_fonte_id' => 'TINYINT UNSIGNED NULL',
    ];
    foreach ($columns as $column => $definition) {
        $check = $conn->query("SHOW COLUMNS FROM usuarios_validacao_pendencias LIKE '" . $conn->real_escape_string($column) . "'");
        if (!$check) {
            error_log('Could not inspect employee validation schema: ' . $conn->error);
            return false;
        }
        if ($check->num_rows === 0 && !$conn->query("ALTER TABLE usuarios_validacao_pendencias ADD COLUMN `$column` $definition")) {
            error_log('Could not add employee validation column ' . $column . ': ' . $conn->error);
            return false;
        }
    }
    $legacyMatriculaIndex = $conn->query("SHOW INDEX FROM usuarios_validacao_pendencias WHERE Key_name = 'ux_validacao_matricula_rh'");
    if (!$legacyMatriculaIndex) {
        error_log('Could not inspect legacy employee validation index: ' . $conn->error);
        return false;
    }
    if ($legacyMatriculaIndex->num_rows > 0
        && !$conn->query('ALTER TABLE usuarios_validacao_pendencias DROP INDEX ux_validacao_matricula_rh')
    ) {
        error_log('Could not replace the legacy employee validation matrícula index: ' . $conn->error);
        return false;
    }
    $sourceMatriculaIndex = $conn->query("SHOW INDEX FROM usuarios_validacao_pendencias WHERE Key_name = 'ux_validacao_fonte_matricula'");
    if (!$sourceMatriculaIndex) {
        error_log('Could not inspect employee source matrícula index: ' . $conn->error);
        return false;
    }
    if ($sourceMatriculaIndex->num_rows === 0
        && !$conn->query('ALTER TABLE usuarios_validacao_pendencias ADD UNIQUE KEY ux_validacao_fonte_matricula (rh_fonte_id, rh_matricula)')
    ) {
        error_log('Could not add employee source matrícula index: ' . $conn->error);
        return false;
    }
    if (!$conn->query("UPDATE usuarios_validacao_pendencias
        SET rh_fonte_id = CASE WHEN origem LIKE 'Complementar | %' THEN 2 ELSE 1 END
        WHERE rh_fonte_id IS NULL AND rh_matricula IS NOT NULL")) {
        error_log('Could not backfill employee validation source IDs: ' . $conn->error);
        return false;
    }

    $matriculaColumn = $conn->query("SHOW FULL COLUMNS FROM usuarios_validacao_pendencias LIKE 'rh_matricula'");
    if (!$matriculaColumn || !$matriculaColumn->num_rows) {
        error_log('Employee validation matrícula column is unavailable.');
        return false;
    }
    $matriculaDefinition = $matriculaColumn->fetch_assoc();
    if (($matriculaDefinition['Collation'] ?? '') !== 'utf8mb4_unicode_ci'
        && !$conn->query("ALTER TABLE usuarios_validacao_pendencias MODIFY rh_matricula VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL")
    ) {
        error_log('Could not align employee validation matrícula collation: ' . $conn->error);
        return false;
    }

    $userIdColumn = $conn->query("SHOW COLUMNS FROM usuarios_validacao_pendencias LIKE 'usuario_id'");
    if (!$userIdColumn || !$userIdColumn->num_rows) {
        error_log('Employee validation user ID column is unavailable.');
        return false;
    }
    $userIdDefinition = $userIdColumn->fetch_assoc();
    if (($userIdDefinition['Null'] ?? '') !== 'YES'
        && !$conn->query('ALTER TABLE usuarios_validacao_pendencias MODIFY usuario_id INT NULL')
    ) {
        error_log('Could not allow unregistered employees in validation queue: ' . $conn->error);
        return false;
    }

    return true;
}

function getDepartmentIdByName($conn, $name)
{
    if (ctype_digit((string)$name) && (int)$name > 0) {
        $id = (int)$name;
        $stmt = $conn->prepare('SELECT id FROM departamentos WHERE id = ? LIMIT 1');
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $validId = (int)($stmt->get_result()->fetch_assoc()['id'] ?? 0);
        $stmt->close();
        return $validId;
    }
    $normalizedName = normalizeTextKey($name);
    $result = $conn->query('SELECT id, nome FROM departamentos');
    if (!$result) {
        return 0;
    }
    while ($department = $result->fetch_assoc()) {
        if (normalizeTextKey($department['nome'] ?? '') === $normalizedName) {
            return (int)$department['id'];
        }
    }
    return 0;
}

function getUserColumnExpression($conn, $columnNames)
{
    $expressions = [];
    foreach ($columnNames as $columnName) {
        $safeColumnName = $conn->real_escape_string($columnName);
        $check = $conn->query("SHOW COLUMNS FROM usuarios LIKE '{$safeColumnName}'");
        if ($check && $check->num_rows > 0) {
            $expressions[] = "NULLIF(TRIM(u.`{$columnName}`), '')";
        }
    }
    if ($expressions === []) {
        return "''";
    }

    return 'COALESCE(' . implode(', ', $expressions) . ', \'\')';
}

function ensureStandardDepartments($conn)
{
    $standardDepartments = [
        'MONT' => 'Montagem',
        'TRAT' => 'Tratamento',
        'INJ' => 'Injecao',
        'MAN-INJ' => 'Manutencao Injecao',
        'MAN-IND' => 'Manutencao Industrial',
        'MAN-MONT' => 'Manutencao Montagem',
        'MAN-TRAT' => 'Manutencao Tratamento',
        'CENTRO-TREIN' => 'Centro de Treinamento',
        'DIRETORES' => 'Diretores',
        'SPARE-PARTS' => 'Spare Parts',
        'LOG-REC' => 'Recebimento',
        'LOG-EXP' => 'Expedição',
    ];
    $existing = [];
    $result = $conn->query('SELECT codigo, nome FROM departamentos');
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $existing[normalizeTextKey($row['nome'] ?? '')] = true;
            $existing['codigo:' . strtoupper((string)$row['codigo'])] = true;
        }
    }
    $insert = $conn->prepare('INSERT INTO departamentos (codigo, nome, ativo) VALUES (?, ?, 1)');
    if (!$insert) {
        return;
    }
    foreach ($standardDepartments as $code => $name) {
        if (isset($existing[normalizeTextKey($name)]) || isset($existing['codigo:' . strtoupper($code)])) {
            continue;
        }
        $insert->bind_param('ss', $code, $name);
        $insert->execute();
    }
    $insert->close();
}

function buildNameAlias($name)
{
    $name = trim((string)$name);
    if ($name === '') {
        return '';
    }

    $parts = preg_split('/\s+/', $name);
    if (count($parts) < 2) {
        return '';
    }

    $firstName = normalizeTextKey($parts[0]);
    $lastName = normalizeTextKey($parts[count($parts) - 1]);

    if ($firstName === '' || $lastName === '') {
        return '';
    }

    return $firstName . '-' . $lastName;
}

function ensureUsuarioLoginAliasColumn($conn)
{
    $res = $conn->query("SHOW COLUMNS FROM usuarios LIKE 'login_alias'");
    if ($res && $res->num_rows === 0) {
        $conn->query("ALTER TABLE usuarios ADD COLUMN login_alias VARCHAR(100) DEFAULT NULL");
    }
}

function syncUsuarioLoginAliases($conn)
{
    $res = $conn->query("SELECT id, nome FROM usuarios WHERE login_alias IS NULL OR login_alias = ''");
    if (!$res) {
        return;
    }

    $stmt = $conn->prepare("UPDATE usuarios SET login_alias = ? WHERE id = ?");
    if (!$stmt) {
        $res->close();
        return;
    }

    while ($row = $res->fetch_assoc()) {
        $alias = buildNameAlias($row['nome'] ?? '');
        if ($alias !== '') {
            $stmt->bind_param('si', $alias, $row['id']);
            $stmt->execute();
        }
    }

    $stmt->close();
    $res->close();
}

function ensureUserStatusHistoryTable(mysqli $conn): bool
{
    return (bool)$conn->query("CREATE TABLE IF NOT EXISTS usuarios_status_historico (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        usuario_id INT NOT NULL,
        usuario_login VARCHAR(100) NOT NULL,
        usuario_nome VARCHAR(255) NOT NULL,
        status_anterior TINYINT(1) NOT NULL,
        status_novo TINYINT(1) NOT NULL,
        motivo VARCHAR(500) DEFAULT NULL,
        alterado_por INT NOT NULL,
        responsavel_nome VARCHAR(255) NOT NULL,
        alterado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_usuario_status_historico (usuario_id, alterado_em)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function recordUserStatusChange(mysqli $conn, array $user, int $newStatus, int $actorId, string $actorName, string $reason): bool
{
    $previousStatus = (int)($user['ativo'] ?? $newStatus);
    if ($previousStatus === $newStatus) {
        return true;
    }

    $stmt = $conn->prepare('INSERT INTO usuarios_status_historico
        (usuario_id, usuario_login, usuario_nome, status_anterior, status_novo, motivo, alterado_por, responsavel_nome)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    if (!$stmt) {
        return false;
    }

    $userId = (int)$user['id'];
    $login = (string)($user['login'] ?? '');
    $name = (string)($user['nome'] ?? $login);
    $reason = mb_substr(trim($reason), 0, 500, 'UTF-8');
    $stmt->bind_param('issiisis', $userId, $login, $name, $previousStatus, $newStatus, $reason, $actorId, $actorName);
    $saved = $stmt->execute();
    $stmt->close();

    return $saved;
}

function ensureAdminUsersTablePreferences(mysqli $conn): bool
{
    return (bool)$conn->query("CREATE TABLE IF NOT EXISTS admin_users_table_preferences (
        user_id INT NOT NULL PRIMARY KEY,
        preferences_json JSON NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function loadAdminUsersTablePreferences(mysqli $conn, int $userId): array
{
    $stmt = $conn->prepare('SELECT preferences_json FROM admin_users_table_preferences WHERE user_id = ? LIMIT 1');
    if (!$stmt) {
        return [];
    }
    $stmt->bind_param('i', $userId);
    if (!$stmt->execute()) {
        $stmt->close();
        return [];
    }
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $decoded = is_array($row) ? json_decode((string)($row['preferences_json'] ?? ''), true) : null;
    return is_array($decoded) ? $decoded : [];
}

function saveAdminUsersTablePreferences(mysqli $conn, int $userId, array $preferences): bool
{
    $json = json_encode($preferences, JSON_UNESCAPED_UNICODE);
    if (!is_string($json)) {
        return false;
    }
    $stmt = $conn->prepare('INSERT INTO admin_users_table_preferences (user_id, preferences_json)
        VALUES (?, ?) ON DUPLICATE KEY UPDATE preferences_json = VALUES(preferences_json), updated_at = CURRENT_TIMESTAMP');
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('is', $userId, $json);
    $saved = $stmt->execute();
    $stmt->close();
    return $saved;
}

function loadUserStatusHistory(mysqli $conn, int $userId): array
{
    $stmt = $conn->prepare('SELECT status_anterior, status_novo, responsavel_nome, alterado_em
        FROM usuarios_status_historico WHERE usuario_id = ? ORDER BY alterado_em DESC, id DESC LIMIT 100');
    if (!$stmt) {
        return [];
    }

    $stmt->bind_param('i', $userId);
    if (!$stmt->execute()) {
        $stmt->close();
        return [];
    }

    $history = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    return $history;
}

$conn = intranetDatabase();
if ($conn->connect_error) {
    die('Erro de conexão: ' . $conn->connect_error);
}
$conn->set_charset('utf8mb4');
$systemAccessReady = ensureSystemAccessSchema($conn);
initializeSupervisorApprovalOnce($conn);
$bulkSystemSystems = [];
if ($systemAccessReady) {
    $bulkSystemResult = $conn->query('SELECT id, nome, access_key FROM sistemas_dashboard WHERE access_key IS NOT NULL AND access_key <> "" ORDER BY nome');
    if ($bulkSystemResult) {
        while ($bulkSystem = $bulkSystemResult->fetch_assoc()) {
            $bulkSystemSystems[] = $bulkSystem;
        }
        $bulkSystemResult->free();
    }
}

$current_user_id = (int)($_SESSION['user_id'] ?? 0);
$current_user_name = trim((string)($_SESSION['nome'] ?? $_SESSION['login'] ?? 'Administrador'));
$statusHistoryReady = ensureUserStatusHistoryTable($conn);
ensureAdminUsersTablePreferences($conn);
$adminUsersTablePreferences = loadAdminUsersTablePreferences($conn, $current_user_id);
$adminUsersTablePreferencesJson = json_encode($adminUsersTablePreferences, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
$validationTablesReady = ensureValidationTables($conn);
$employeeSourceTablesReady = ensureEmployeeSourceTables($conn);
ensureStandardDepartments($conn);

// Garantir coluna departamento_id em usuarios (opcional)
$res = $conn->query("SHOW COLUMNS FROM usuarios LIKE 'departamento_id'");
if ($res && $res->num_rows === 0) {
    $conn->query("ALTER TABLE usuarios ADD COLUMN departamento_id INT DEFAULT NULL");
}
// Garantir coluna matricula em usuarios (opcional)
$res = $conn->query("SHOW COLUMNS FROM usuarios LIKE 'matricula'");
if ($res && $res->num_rows === 0) {
    $conn->query("ALTER TABLE usuarios ADD COLUMN matricula VARCHAR(100) DEFAULT NULL");
}
// Garantir coluna permissions (JSON/Text) em usuarios
$res = $conn->query("SHOW COLUMNS FROM usuarios LIKE 'permissions'");
if ($res && $res->num_rows === 0) {
    $conn->query("ALTER TABLE usuarios ADD COLUMN permissions TEXT DEFAULT NULL");
}
// Garantir coluna funcionario em usuarios
$res = $conn->query("SHOW COLUMNS FROM usuarios LIKE 'funcionario'");
if ($res && $res->num_rows === 0) {
    $conn->query("ALTER TABLE usuarios ADD COLUMN funcionario TINYINT(1) NOT NULL DEFAULT 0");
}
$cpfColumnCheck = $conn->query("SHOW COLUMNS FROM usuarios LIKE 'cpf'");
if ($cpfColumnCheck && $cpfColumnCheck->num_rows === 0) {
    $conn->query("ALTER TABLE usuarios ADD COLUMN cpf VARCHAR(11) DEFAULT NULL");
}
$setorColumnCheck = $conn->query("SHOW COLUMNS FROM usuarios LIKE 'setor'");
if ($setorColumnCheck && $setorColumnCheck->num_rows === 0) {
    $conn->query("ALTER TABLE usuarios ADD COLUMN setor VARCHAR(255) DEFAULT NULL");
}
$cpfColumnCheck = $conn->query("SHOW COLUMNS FROM usuarios LIKE 'cpf'");
$hasCpfColumn = $cpfColumnCheck && $cpfColumnCheck->num_rows > 0;
$dataAdmissaoCheck = $conn->query("SHOW COLUMNS FROM usuarios LIKE 'data_admissao'");
$hasDataAdmissaoColumn = $dataAdmissaoCheck && $dataAdmissaoCheck->num_rows > 0;
$employmentTypeCheck = $conn->query("SHOW COLUMNS FROM usuarios LIKE 'vinculo_empregaticio'");
$hasEmploymentTypeColumn = $employmentTypeCheck && $employmentTypeCheck->num_rows > 0;
$setorCheck = $conn->query("SHOW COLUMNS FROM usuarios LIKE 'setor'");
$hasSetorColumn = $setorCheck && $setorCheck->num_rows > 0;
$centroCustoCheck = $conn->query("SHOW COLUMNS FROM usuarios LIKE 'centro_custo_nome'");
$hasCentroCustoColumn = $centroCustoCheck && $centroCustoCheck->num_rows > 0;
$estabelecimentoCheck = $conn->query("SHOW COLUMNS FROM usuarios LIKE 'estabelecimento_nome'");
$hasEstabelecimentoColumn = $estabelecimentoCheck && $estabelecimentoCheck->num_rows > 0;
$originExpression = getUserColumnExpression($conn, ['centro_custo_nome', 'o_nome', 'origem', 'centro_custo', 'departamento_origem']);
$workplaceExpression = getUserColumnExpression($conn, ['estabelecimento_nome', 'empresa_razao_social']);
$cargoCheckForValidation = $conn->query("SHOW COLUMNS FROM usuarios LIKE 'cargo'");
$hasCargoForValidation = $cargoCheckForValidation && $cargoCheckForValidation->num_rows > 0;
if (!$hasCargoForValidation) {
    $conn->query("ALTER TABLE usuarios ADD COLUMN cargo VARCHAR(255) DEFAULT NULL");
    $hasCargoForValidation = true;
}
$canDetectValidation = $validationTablesReady
    && $employeeSourceTablesReady
    && $hasCpfColumn
    && $hasSetorColumn;

// Ações POST
$message = '';
$validationScanCompleted = false;
$validationScanSummary = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf_token = $_POST['csrf_token'] ?? '';
    $action = (string)($_POST['action'] ?? '');
    if (!validateCsrfToken($csrf_token)) {
        http_response_code(419);
        header('Cache-Control: no-store, private');
        if (in_array($action, ['check_employee_source_files', 'save_table_preferences', 'bulk_save_permissions'], true)) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'message' => 'A sessão ou o formulário expirou. Atualize a página e tente novamente.']);
            exit();
        }
        $message = 'Token CSRF inválido. Por favor atualize a página e tente novamente.';
    } else {
        if ($action === 'save_table_preferences') {
            header('Content-Type: application/json; charset=utf-8');
            $preferences = json_decode((string)($_POST['preferences'] ?? ''), true);
            if (!is_array($preferences)) {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => 'Preferências inválidas.']);
                exit();
            }
            $allowedKeys = ['widths', 'order', 'hidden', 'view'];
            $sanitized = [];
            foreach ($allowedKeys as $key) {
                if (isset($preferences[$key])) {
                    $sanitized[$key] = $preferences[$key];
                }
            }
            if (saveAdminUsersTablePreferences($conn, $current_user_id, $sanitized)) {
                echo json_encode(['success' => true, 'message' => 'Preferências da tabela salvas.']);
            } else {
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => 'Não foi possível salvar as preferências da tabela.']);
            }
            exit();
        }

        if ($action === 'bulk_save_permissions') {
            header('Content-Type: application/json; charset=utf-8');
            $permissionScope = (string)($_POST['permission_scope'] ?? 'selected');
            $selectedUsers = array_values(array_unique(array_filter(array_map('intval', $_POST['selected_users'] ?? []), static fn(int $id): bool => $id > 0)));
            $systemKeys = is_array($_POST['system_keys'] ?? null) ? $_POST['system_keys'] : [];
            $departmentId = (int)($_POST['department_id'] ?? 0);
            $departmentName = '';
            if ($permissionScope === 'department') {
                if ($departmentId <= 0) {
                    http_response_code(422);
                    echo json_encode(['success' => false, 'message' => 'Selecione um departamento.']);
                    exit();
                }
                $departmentStmt = $conn->prepare('SELECT nome FROM departamentos WHERE id = ? LIMIT 1');
                if (!$departmentStmt) {
                    http_response_code(500);
                    echo json_encode(['success' => false, 'message' => 'Não foi possível validar o departamento.']);
                    exit();
                }
                $departmentStmt->bind_param('i', $departmentId);
                $departmentStmt->execute();
                $departmentName = (string)($departmentStmt->get_result()->fetch_assoc()['nome'] ?? '');
                $departmentStmt->close();
                if ($departmentName === '') {
                    http_response_code(422);
                    echo json_encode(['success' => false, 'message' => 'O departamento selecionado não existe.']);
                    exit();
                }
            } elseif ($permissionScope === 'selected' && $selectedUsers === []) {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => 'Selecione pelo menos um colaborador.']);
                exit();
            } elseif ($permissionScope !== 'selected') {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => 'Escopo de permissões inválido.']);
                exit();
            }
            if ($systemKeys === []) {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => 'Selecione pelo menos um sistema.']);
                exit();
            }

            $validSystems = [];
            $systemResult = $conn->query("SELECT access_key FROM sistemas_dashboard WHERE access_key IS NOT NULL AND access_key <> ''");
            if ($systemResult) {
                while ($systemRow = $systemResult->fetch_assoc()) {
                    $validSystems[(string)$systemRow['access_key']] = true;
                }
                $systemResult->free();
            }
            $systemKeys = array_values(array_unique(array_filter(array_map('strval', $systemKeys), static fn(string $key): bool => isset($validSystems[$key]))));
            if ($systemKeys === []) {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => 'Nenhum sistema válido foi selecionado.']);
                exit();
            }

            if ($permissionScope === 'department') {
                $userResult = $conn->prepare('SELECT id, nome, ativo FROM usuarios WHERE departamento_id = ? AND ativo = 1 ORDER BY nome');
                if ($userResult) {
                    $userResult->bind_param('i', $departmentId);
                }
            } else {
                $placeholders = implode(',', array_fill(0, count($selectedUsers), '?'));
                $types = str_repeat('i', count($selectedUsers));
                $userResult = $conn->prepare("SELECT id, nome, ativo FROM usuarios WHERE id IN ($placeholders)");
                if ($userResult) {
                    $userResult->bind_param($types, ...$selectedUsers);
                }
            }
            if (!$userResult) {
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => 'Não foi possível carregar os colaboradores selecionados.']);
                exit();
            }
            if (!$userResult->execute()) {
                $userResult->close();
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => 'Não foi possível carregar os colaboradores selecionados.']);
                exit();
            }
            $selectedRows = $userResult->get_result()->fetch_all(MYSQLI_ASSOC);
            $userResult->close();
            if ($selectedRows === []) {
                http_response_code(422);
                $message = $permissionScope === 'department'
                    ? 'Não há colaboradores ativos nesse departamento.'
                    : 'Os colaboradores selecionados não foram encontrados.';
                echo json_encode(['success' => false, 'message' => $message]);
                exit();
            }

            $insert = $conn->prepare('INSERT INTO usuario_sistema_acessos (user_id, system_key, allowed)
                VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE allowed = 1');
            $successes = [];
            $failures = [];
            if ($insert) {
                foreach ($selectedRows as $selectedRow) {
                    $userId = (int)$selectedRow['id'];
                    $userName = (string)$selectedRow['nome'];
                    $userHadFailure = false;
                    foreach ($systemKeys as $systemKey) {
                        $insert->bind_param('is', $userId, $systemKey);
                        if (!$insert->execute()) {
                            $userHadFailure = true;
                            $failures[] = $userName . ': ' . $systemKey;
                        }
                    }
                    if (!$userHadFailure) {
                        $successes[] = $userName;
                    }
                }
                $insert->close();
            } else {
                foreach ($selectedRows as $selectedRow) {
                    $failures[] = (string)$selectedRow['nome'];
                }
            }

            echo json_encode([
                'success' => true,
                'granted' => count($successes),
                'failed' => count($failures),
                'successes' => array_values(array_unique($successes)),
                'failures' => array_values(array_unique($failures)),
                'systems' => $systemKeys,
                'department' => $permissionScope === 'department' ? $departmentName : null,
            ]);
            exit();
        }

        if ($action === 'check_employee_source_files') {
            header('Content-Type: application/json; charset=utf-8');
            if (!$canDetectValidation) {
                http_response_code(503);
                echo json_encode(['success' => false, 'message' => 'A verificação automática das fontes de funcionários não está disponível.']);
                exit();
            }

            if ($employeeSourceReferenceMode) {
                echo json_encode([
                    'success' => true,
                    'new_file' => false,
                    'changed_sources' => [],
                    'fingerprint' => hash('sha256', 'intranet-reference-employee-sources-v1'),
                    'reference_mode' => true,
                ]);
                exit();
            }

            try {
                $principalFile = getEmployeeSourceFileMetadata($principalStaffCsvPath);
                $principalDismissedFile = getEmployeeSourceFileMetadata($principalTerminatedStaffCsvPath);
                $latestSecondaryFile = getSecondaryStaffXlsxMetadata(
                    findLatestSecondaryStaffXlsx($secondaryStaffDirectory)
                );
                $scanState = $conn->query('SELECT secondary_path, secondary_size, secondary_modified,
                        primary_path, primary_size, primary_modified,
                        primary_terminated_path, primary_terminated_size,
                        primary_terminated_modified
                    FROM usuarios_validacao_source_scan WHERE id = 1');
                if (!$scanState) {
                    throw new RuntimeException('Não foi possível consultar o estado da última varredura das fontes.');
                }
                $lastScan = $scanState->fetch_assoc();
                $scanState->free();
                $changedSources = employeeSourceFilesNeedingScan(
                    $lastScan ?: null,
                    [
                        'Principal' => $principalFile,
                        'Complementar' => $latestSecondaryFile,
                        'Principal desligados' => $principalDismissedFile,
                    ]
                );

                echo json_encode([
                    'success' => true,
                    'new_file' => $changedSources !== [],
                    'changed_sources' => $changedSources,
                    'fingerprint' => hash(
                        'sha256',
                        json_encode(
                            [
                                $principalFile['path'], $principalFile['modified'], $principalFile['size'],
                                $latestSecondaryFile['path'], $latestSecondaryFile['modified'], $latestSecondaryFile['size'],
                                $principalDismissedFile['path'], $principalDismissedFile['modified'], $principalDismissedFile['size'],
                            ],
                            JSON_UNESCAPED_SLASHES
                        ) ?: ''
                    ),
                ]);
            } catch (Throwable $exception) {
                error_log('Employee source auto-detection failed: ' . $exception->getMessage());
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => 'Não foi possível verificar os arquivos atuais das fontes de funcionários.']);
            }
            exit();
        }

        if ($action === 'detect_validation') {
            if (!$canDetectValidation) {
                $message = 'A validação de funcionários não está disponível: verifique a estrutura do banco.';
            } elseif (
                $employeeSourceReferenceMode
                && (!isset($_FILES['secondary_file']) || (int)($_FILES['secondary_file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE)
            ) {
                $referenceTransactionStarted = false;
                try {
                    $referenceSourceRecords = getReferenceEmployeeSourceRecords();
                    $findReferencePending = $conn->prepare('SELECT id, status_validacao, origem, rh_fonte_id, rh_matricula
                        FROM usuarios_validacao_pendencias
                        WHERE rh_fonte_id = ? AND rh_matricula = ?
                        ORDER BY id DESC');
                    $insertReferencePending = $conn->prepare("INSERT INTO usuarios_validacao_pendencias
                        (usuario_id, cargo_atual, cargo_sugerido, departamento_atual_id, departamento_sugerido, origem, regra_classificacao, tipo_pendencia, status_validacao, rh_cpf, rh_matricula, rh_nome, rh_email, rh_setor, rh_endereco, rh_data_admissao, rh_fonte_id)
                        VALUES (NULL, '', ?, NULL, ?, ?, ?, 'NOVO', ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    $refreshReferencePending = $conn->prepare("UPDATE usuarios_validacao_pendencias
                        SET cargo_sugerido=?, departamento_sugerido=?, origem=?, regra_classificacao=?, status_validacao=?,
                            rh_cpf=?, rh_nome=?, rh_email=?, rh_setor=?, rh_endereco=?, rh_data_admissao=?, rh_matricula=?, rh_fonte_id=?
                        WHERE id=? AND status_validacao IN ('PENDENTE','REVISAR')");
                    if (!$findReferencePending || !$insertReferencePending || !$refreshReferencePending) {
                        throw new RuntimeException('Não foi possível preparar as pendências fictícias.');
                    }

                    $created = 0;
                    $refreshed = 0;
                    $alreadyResolved = 0;
                    $conn->begin_transaction();
                    $referenceTransactionStarted = true;
                    foreach ($referenceSourceRecords as $sourceName => $employees) {
                        $sourceId = employeeSourceId($sourceName);
                        foreach ($employees as $employee) {
                            $findReferencePending->bind_param('is', $sourceId, $employee['matricula']);
                            if (!$findReferencePending->execute()) {
                                throw new RuntimeException('Falha ao consultar pendência fictícia.');
                            }
                            $pendingSelection = selectEmployeeSourcePendingRecord(
                                $findReferencePending->get_result()->fetch_all(MYSQLI_ASSOC),
                                $sourceId,
                                $employee['matricula']
                            );
                            $pendingRecord = $pendingSelection['record'];
                            if ($pendingSelection['superseded']) {
                                continue;
                            }
                            if ($pendingRecord && !in_array($pendingRecord['status_validacao'], ['PENDENTE', 'REVISAR'], true)) {
                                $alreadyResolved++;
                                continue;
                            }

                            $origin = 'REFERÊNCIA | ' . implode(' | ', array_filter([
                                trim((string)$employee['setor']),
                                trim((string)$employee['estabelecimento']),
                            ]));
                            if ($sourceName === 'Complementar') {
                                $origin = 'Complementar | ' . $origin;
                            }
                            $suggestion = suggestDepartmentForUser($origin, $employee['cargo']);
                            $status = $suggestion['department'] === 'REVISAR' ? 'REVISAR' : 'PENDENTE';
                            $employeeAddress = (string)($employee['endereco'] ?? '');
                            $employeeEmail = (string)($employee['email'] ?? '');
                            $employeeAdmissionDate = $employee['data_admissao'] ?? null;
                            if ($pendingRecord) {
                                $pendingId = (int)$pendingRecord['id'];
                                $refreshReferencePending->bind_param(
                                    'ssssssssssssii',
                                    $employee['cargo'],
                                    $suggestion['department'],
                                    $origin,
                                    $suggestion['rule'],
                                    $status,
                                    $employee['cpf'],
                                    $employee['nome'],
                                    $employeeEmail,
                                    $employee['setor'],
                                    $employeeAddress,
                                    $employeeAdmissionDate,
                                    $employee['matricula'],
                                    $sourceId,
                                    $pendingId
                                );
                                if (!$refreshReferencePending->execute()) {
                                    throw new RuntimeException('Falha ao atualizar pendência fictícia.');
                                }
                                $refreshed += $refreshReferencePending->affected_rows > 0 ? 1 : 0;
                            } else {
                                $insertReferencePending->bind_param(
                                    'ssssssssssssi',
                                    $employee['cargo'],
                                    $suggestion['department'],
                                    $origin,
                                    $suggestion['rule'],
                                    $status,
                                    $employee['cpf'],
                                    $employee['matricula'],
                                    $employee['nome'],
                                    $employeeEmail,
                                    $employee['setor'],
                                    $employeeAddress,
                                    $employeeAdmissionDate,
                                    $sourceId
                                );
                                if (!$insertReferencePending->execute()) {
                                    throw new RuntimeException('Falha ao registrar pendência fictícia.');
                                }
                                $created += $insertReferencePending->affected_rows > 0 ? 1 : 0;
                            }
                        }
                    }
                    $pendingCountResult = $conn->query("SELECT COUNT(*) AS total
                        FROM usuarios_validacao_pendencias
                        WHERE status_validacao IN ('PENDENTE','REVISAR')");
                    if (!$pendingCountResult) {
                        throw new RuntimeException('Não foi possível consultar a fila de validação.');
                    }
                    $pendingCount = (int)($pendingCountResult->fetch_assoc()['total'] ?? 0);
                    $pendingCountResult->free();
                    $conn->commit();
                    $referenceTransactionStarted = false;
                    $findReferencePending->close();
                    $insertReferencePending->close();
                    $refreshReferencePending->close();

                    $message = 'Validação com dados de referência: ' . $created . ' pendência(s) fictícia(s) criada(s), '
                        . $refreshed . ' atualizada(s) e ' . $alreadyResolved . ' já concluída(s). '
                        . 'Nenhuma conta foi criada ou alterada; desligamentos não são comparados com dados de referência.';
                    $validationScanSummary = [
                        'reference_mode' => true,
                        'created' => $created,
                        'matched' => 0,
                        'pending' => $pendingCount,
                        'refreshed' => $refreshed,
                        'principal_count' => count($referenceSourceRecords['Principal']),
                        'secondary_count' => count($referenceSourceRecords['Complementar']),
                        'uploaded_secondary' => false,
                        'secondary_filename' => 'Registros locais de referência',
                        'principal_matriculas_atualizadas' => 0,
                        'automatic_deactivations' => 0,
                        'offboarding_queued' => 0,
                        'offboarding_pending' => null,
                        'secondary_rows' => count($referenceSourceRecords['Complementar']),
                        'secondary_valid' => count($referenceSourceRecords['Complementar']),
                        'secondary_skipped' => 0,
                        'already_resolved' => $alreadyResolved,
                        'source_conflicts' => 0,
                        'principal_preferred_duplicates' => 0,
                    ];
                    $validationScanCompleted = true;
                } catch (Throwable $exception) {
                    if ($referenceTransactionStarted) {
                        $conn->rollback();
                    }
                    error_log('Reference employee validation detection failed: ' . $exception->getMessage());
                    $message = 'Não foi possível concluir a verificação de validação: ' . $exception->getMessage();
                }
            } else {
                try {
                    $uploadedSecondaryFile = false;
                    $uploadedFile = $_FILES['secondary_file'] ?? null;
                    $uploadedSecondaryFile = is_array($uploadedFile)
                        && (int)($uploadedFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
                    $referenceSourceMode = !$uploadedSecondaryFile && $employeeSourceReferenceMode;
                    $referenceSourceRecords = $referenceSourceMode ? getReferenceEmployeeSourceRecords() : [];
                    $secondaryFileMetadata = $referenceSourceMode
                        ? ['path' => '', 'name' => 'Registros locais de referência', 'size' => 0, 'modified' => 0]
                        : ($uploadedSecondaryFile
                            ? getUploadedSecondaryStaffXlsxMetadata($uploadedFile)
                            : getSecondaryStaffXlsxMetadata(findLatestSecondaryStaffXlsx($secondaryStaffDirectory)));
                    $rhFile = $principalStaffCsvPath;
                    $principalDismissedFilePath = $principalTerminatedStaffCsvPath;
                    $principalFileMetadata = $referenceSourceMode
                        ? ['path' => '', 'name' => 'Registros locais de referência', 'size' => 0, 'modified' => 0]
                        : ($uploadedSecondaryFile ? null : getEmployeeSourceFileMetadata($rhFile));
                    $principalDismissedFileMetadata = $referenceSourceMode
                        ? ['path' => '', 'name' => 'Sem registros locais de desligamento', 'size' => 0, 'modified' => 0]
                        : ($uploadedSecondaryFile ? null : getEmployeeSourceFileMetadata($principalDismissedFilePath));
                    $secondaryFile = $secondaryFileMetadata['path'];
                    $principalEmployees = $uploadedSecondaryFile
                        ? []
                        : array_map(
                            static function (array $employee): array {
                                $employee['fonte'] = 'Principal';
                                return $employee;
                            },
                            $referenceSourceMode ? $referenceSourceRecords['Principal'] : readRhStaffCsv($rhFile)
                        );
                    $dismissedEmployees = [];
                    $dismissedImportStats = ['rows_with_data' => 0, 'valid_rows' => 0, 'skipped_rows' => 0];
                    if (!$uploadedSecondaryFile && !$referenceSourceMode) {
                        $dismissedEmployees = readRhStaffCsv($principalDismissedFilePath, $dismissedImportStats);
                        if ($dismissedImportStats['skipped_rows'] > 0) {
                            throw new RuntimeException(
                                'O arquivo configurado de desligamentos está vazio ou contém linhas inválidas. Nenhuma conta foi inativada; corrija o arquivo e tente novamente.'
                            );
                        }
                    }
                    if (!$referenceSourceMode && !is_file($secondaryFile)) {
                        throw new RuntimeException('A fonte complementar não está acessível. Verifique SECONDARY_STAFF_DIRECTORY e as permissões da conta do servidor web.');
                    }
                    $secondaryImportStats = $referenceSourceMode
                        ? [
                            'rows_with_data' => count($referenceSourceRecords['Complementar']),
                            'valid_rows' => count($referenceSourceRecords['Complementar']),
                            'skipped_rows' => 0,
                        ]
                        : [];
                    $secondaryEmployees = array_map(
                        static function (array $employee): array {
                            $employee['fonte'] = 'Complementar';
                            return $employee;
                        },
                        $referenceSourceMode
                            ? $referenceSourceRecords['Complementar']
                            : readSecondaryStaffXlsx($secondaryFile, $secondaryImportStats)
                    );
                    $rhEmployees = array_merge($principalEmployees, $secondaryEmployees);
                    $offboardingUsers = [];
                    $offboardingMissingUsers = [];
                    $offboardingTerminatedUsers = [];
                    $automaticallyDeactivated = 0;
                    $offboardingAmbiguousUsers = [];
                    $offboardingSourceMetadata = null;
                    if (!$uploadedSecondaryFile) {
                        $offboardingSourceMetadata = [
                            'principal_name' => basename($rhFile),
                            'secondary_name' => $secondaryFileMetadata['name'],
                            'principal_modified' => date('Y-m-d H:i:s', (int)$principalFileMetadata['modified']),
                            'secondary_modified' => date('Y-m-d H:i:s', (int)$secondaryFileMetadata['modified']),
                            'dismissed_name' => basename($principalDismissedFilePath),
                            'dismissed_modified' => date('Y-m-d H:i:s', (int)$principalDismissedFileMetadata['modified']),
                        ];
                        $offboardingSourceMatriculas = employeeSourceMatriculaIndex($principalEmployees, $secondaryEmployees);
                        $offboardingUsersResult = $conn->query("SELECT id, login, nome, ativo, funcionario, cpf, matricula
                            FROM usuarios
                            WHERE ativo = 1 AND funcionario = 1 AND matricula IS NOT NULL AND matricula <> ''");
                        if (!$offboardingUsersResult) {
                            throw new RuntimeException('Falha ao carregar funcionários ativos para a reconciliação.');
                        }
                        while ($offboardingUser = $offboardingUsersResult->fetch_assoc()) {
                            $offboardingUsers[] = $offboardingUser;
                        }
                        $offboardingUsersResult->free();
                        $offboardingMissingUsers = findActiveEmployeeUsersMissingFromSources(
                            $offboardingUsers,
                            $offboardingSourceMatriculas
                        );
                        $dismissedMatriculaCounts = [];
                        foreach ($dismissedEmployees as $dismissedEmployee) {
                            $matriculaKey = normalizeEmployeeSourceMatricula((string)$dismissedEmployee['matricula']);
                            $dismissedMatriculaCounts[$matriculaKey] = ($dismissedMatriculaCounts[$matriculaKey] ?? 0) + 1;
                        }
                        foreach ($dismissedEmployees as $dismissedEmployee) {
                            $dismissedMatricula = (string)$dismissedEmployee['matricula'];
                            $dismissedMatriculaKey = normalizeEmployeeSourceMatricula($dismissedMatricula);
                            $matchedUsers = findActiveUsersForTerminatedMatricula($offboardingUsers, $dismissedMatricula);
                            if (($dismissedMatriculaCounts[$dismissedMatriculaKey] ?? 0) !== 1 || count($matchedUsers) !== 1) {
                                foreach ($matchedUsers as $ambiguousUser) {
                                    $offboardingAmbiguousUsers[(int)$ambiguousUser['id']] = [
                                        'user' => $ambiguousUser,
                                        'reason' => 'Matrícula ambígua na lista principal de desligamentos',
                                    ];
                                }
                                continue;
                            }
                            $offboardingTerminatedUsers[] = [
                                'user' => $matchedUsers[0],
                                'matricula' => $dismissedMatricula,
                            ];
                            $offboardingSourceMatriculas[$dismissedMatriculaKey] = true;
                        }
                        $offboardingMissingUsers = array_values(array_filter(
                            $offboardingMissingUsers,
                            static fn(array $user): bool => !isset($offboardingAmbiguousUsers[(int)$user['id']])
                        ));
                    }
                    $findSourceLink = $conn->prepare("SELECT ufc.usuario_id, ufc.cpf,
                            u.cpf AS usuario_cpf, u.matricula AS usuario_matricula
                        FROM usuarios_fontes_cadastro ufc
                        JOIN usuarios u ON u.id = ufc.usuario_id
                        WHERE ufc.fonte_id = ? AND ufc.matricula = ? LIMIT 1");
                    $findByMatricula = $conn->prepare('SELECT id, cpf FROM usuarios WHERE matricula = ? LIMIT 2');
                    $findByCpf = $conn->prepare("SELECT u.id, u.matricula, u.cpf
                        FROM usuarios u
                        LEFT JOIN usuarios_fontes_cadastro principal_link
                            ON principal_link.usuario_id = u.id AND principal_link.fonte_id = " . EMPLOYEE_SOURCE_PRIMARY . "
                        WHERE u.cpf = ?
                        ORDER BY (principal_link.usuario_id IS NOT NULL) DESC, (u.ativo = 1) DESC, u.id ASC
                        LIMIT 2");
                    $findPending = $conn->prepare('SELECT id, status_validacao, origem, rh_fonte_id, rh_matricula
                        FROM usuarios_validacao_pendencias
                        WHERE (rh_fonte_id = ? AND rh_matricula = ?) OR rh_cpf = ?
                        ORDER BY (rh_fonte_id = ' . EMPLOYEE_SOURCE_PRIMARY . ') DESC, id DESC');
                    $insertPending = $conn->prepare("INSERT INTO usuarios_validacao_pendencias
                        (usuario_id, cargo_atual, cargo_sugerido, departamento_atual_id, departamento_sugerido, origem, regra_classificacao, tipo_pendencia, status_validacao, rh_cpf, rh_matricula, rh_nome, rh_email, rh_setor, rh_endereco, rh_data_admissao, rh_fonte_id)
                        VALUES (NULL, '', ?, NULL, ?, ?, ?, 'NOVO', ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    $refreshPending = $conn->prepare("UPDATE usuarios_validacao_pendencias
                        SET cargo_sugerido=?, departamento_sugerido=?, origem=?, regra_classificacao=?, status_validacao=?,
                            rh_cpf=?, rh_nome=?, rh_email=?, rh_setor=?, rh_endereco=?, rh_data_admissao=?, rh_matricula=?, rh_fonte_id=?
                        WHERE id=? AND status_validacao IN ('PENDENTE','REVISAR')");
                    if (!$findSourceLink || !$findByMatricula || !$findByCpf || !$findPending || !$insertPending || !$refreshPending) {
                        throw new RuntimeException('Não foi possível preparar a consulta dos funcionários.');
                    }

                    $created = 0;
                    $refreshed = 0;
                    $matched = 0;
                    $principalMatriculasAtualizadas = 0;
                    $sourceConflicts = 0;
                    $principalPreferredDuplicates = 0;
                    $alreadyResolved = 0;
                    $offboardingQueued = 0;
                    $markOffboardingPresent = !$uploadedSecondaryFile
                        ? $conn->prepare("UPDATE usuarios_desligamento_pendencias
                            SET status='LOCALIZADO', resolvido_por=NULL, resolvido_em=NULL
                            WHERE usuario_id=? AND status IN ('PENDENTE','MANTIDO','DESATIVADO')")
                        : null;
                    $saveOffboardingPending = !$uploadedSecondaryFile
                        ? $conn->prepare("INSERT INTO usuarios_desligamento_pendencias
                            (usuario_id, primary_file, secondary_file, primary_modified, secondary_modified, motivo)
                            VALUES (?, ?, ?, ?, ?, ?)
                            ON DUPLICATE KEY UPDATE
                                primary_file=VALUES(primary_file),
                                secondary_file=VALUES(secondary_file),
                                primary_modified=VALUES(primary_modified),
                                secondary_modified=VALUES(secondary_modified),
                                motivo=VALUES(motivo),
                                ultima_varredura=CURRENT_TIMESTAMP,
                                resolvido_por=CASE WHEN status IN ('LOCALIZADO','DESATIVADO') THEN NULL ELSE resolvido_por END,
                                resolvido_em=CASE WHEN status IN ('LOCALIZADO','DESATIVADO') THEN NULL ELSE resolvido_em END,
                                status='PENDENTE',
                                resolvido_por=NULL,
                                resolvido_em=NULL")
                        : null;
                    if ((!$uploadedSecondaryFile && (!$markOffboardingPresent || !$saveOffboardingPending))) {
                        throw new RuntimeException('Não foi possível preparar a fila de revisão de desligamentos.');
                    }
                    $conn->begin_transaction();
                    $transactionStarted = true;
                    if (!$uploadedSecondaryFile) {
                        foreach ($offboardingTerminatedUsers as $terminatedRecord) {
                            $terminatedUser = $terminatedRecord['user'];
                            $dismissedMatricula = $terminatedRecord['matricula'];
                            $terminatedUserId = (int)$terminatedUser['id'];
                            if (!$statusHistoryReady) {
                                $offboardingAmbiguousUsers[$terminatedUserId] = [
                                    'user' => $terminatedUser,
                                    'reason' => 'Histórico indisponível; inativação automática bloqueada',
                                ];
                                continue;
                            }
                            if (!$conn->query('SAVEPOINT auto_offboarding')) {
                                throw new RuntimeException('Não foi possível proteger a transação da inativação automática.');
                            }
                            try {
                                if (!recordUserStatusChange(
                                    $conn,
                                    $terminatedUser,
                                    0,
                                    0,
                                    'Rotina automática da fonte principal',
                                    'Inativado automaticamente: listado em ' . basename($principalDismissedFilePath)
                                        . ' com matrícula ' . $dismissedMatricula . '.'
                                )) {
                                    throw new RuntimeException('Falha ao registrar o histórico de status.');
                                }
                                $deactivateTerminatedUser = $conn->prepare('UPDATE usuarios SET ativo=0 WHERE id=? AND ativo=1');
                                if (!$deactivateTerminatedUser) {
                                    throw new RuntimeException('Falha ao preparar a inativação automática.');
                                }
                                $deactivateTerminatedUser->bind_param('i', $terminatedUserId);
                                if (!$deactivateTerminatedUser->execute() || $deactivateTerminatedUser->affected_rows !== 1) {
                                    $deactivateTerminatedUser->close();
                                    throw new RuntimeException('O status do funcionário mudou durante a verificação.');
                                }
                                $deactivateTerminatedUser->close();
                                if (!$conn->query('RELEASE SAVEPOINT auto_offboarding')) {
                                    throw new RuntimeException('Não foi possível concluir a transação isolada da inativação.');
                                }
                                $automaticallyDeactivated++;
                            } catch (Throwable $exception) {
                                if (!$conn->query('ROLLBACK TO SAVEPOINT auto_offboarding')) {
                                    throw new RuntimeException('Falha ao reverter uma inativação automática incompleta.', 0, $exception);
                                }
                                if (!$conn->query('RELEASE SAVEPOINT auto_offboarding')) {
                                    throw new RuntimeException('Falha ao liberar a transação isolada após erro de inativação.', 0, $exception);
                                }
                                error_log('Automatic employee offboarding failed for user ' . $terminatedUserId . ': ' . $exception->getMessage());
                                $offboardingAmbiguousUsers[$terminatedUserId] = [
                                    'user' => $terminatedUser,
                                    'reason' => 'Falha na inativação automática; requer validação manual',
                                ];
                            }
                        }
                        foreach ($offboardingUsers as $offboardingUser) {
                            $matriculaKey = normalizeEmployeeSourceMatricula((string)($offboardingUser['matricula'] ?? ''));
                            if ($matriculaKey !== '' && isset($offboardingSourceMatriculas[$matriculaKey])) {
                                $offboardingUserId = (int)$offboardingUser['id'];
                                $markOffboardingPresent->bind_param('i', $offboardingUserId);
                                if (!$markOffboardingPresent->execute()) {
                                    throw new RuntimeException('Falha ao reconciliar funcionário localizado nas fontes.');
                                }
                            }
                        }
                        foreach ($offboardingMissingUsers as $offboardingUser) {
                            $offboardingAmbiguousUsers[(int)$offboardingUser['id']] ??= [
                                'user' => $offboardingUser,
                                'reason' => 'Matrícula ausente das fontes ativas',
                            ];
                        }
                        foreach ($offboardingAmbiguousUsers as $pendingRecord) {
                            $pendingUser = $pendingRecord['user'];
                            $offboardingUserId = (int)$pendingUser['id'];
                            $principalFileName = $offboardingSourceMetadata['principal_name'];
                            $secondaryFileName = $offboardingSourceMetadata['secondary_name'];
                            $principalModifiedAt = $offboardingSourceMetadata['principal_modified'];
                            $secondaryModifiedAt = $offboardingSourceMetadata['secondary_modified'];
                            $offboardingReason = $pendingRecord['reason'];
                            $saveOffboardingPending->bind_param(
                                'isssss',
                                $offboardingUserId,
                                $principalFileName,
                                $secondaryFileName,
                                $principalModifiedAt,
                                $secondaryModifiedAt,
                                $offboardingReason
                            );
                            if (!$saveOffboardingPending->execute()) {
                                throw new RuntimeException('Falha ao registrar funcionário para revisão manual.');
                            }
                            $offboardingQueued += $saveOffboardingPending->affected_rows === 1 ? 1 : 0;
                        }
                    }
                    foreach ($rhEmployees as $employee) {
                        $sourceId = employeeSourceId($employee['fonte']);
                        $findSourceLink->bind_param('is', $sourceId, $employee['matricula']);
                        if (!$findSourceLink->execute()) {
                            throw new RuntimeException('Falha ao consultar matrícula vinculada à fonte.');
                        }
                        $sourceLink = $findSourceLink->get_result()->fetch_assoc();
                        if ($sourceLink) {
                            $mappedUserId = (int)$sourceLink['usuario_id'];
                            $mappedCpf = preg_replace('/\D+/', '', (string)($sourceLink['cpf'] ?? '')) ?? '';
                            $mappedUserCpf = preg_replace('/\D+/', '', (string)($sourceLink['usuario_cpf'] ?? '')) ?? '';
                            if (($mappedCpf !== '' && $mappedCpf !== $employee['cpf'])
                                || ($mappedUserCpf !== '' && $mappedUserCpf !== $employee['cpf'])
                            ) {
                                $sourceConflicts++;
                                continue;
                            }
                            if (!linkUserToEmployeeSource(
                                $conn,
                                $sourceId,
                                $employee['matricula'],
                                $employee['cpf'],
                                $mappedUserId,
                                (string)($employee['endereco'] ?? '')
                            )) {
                                $sourceConflicts++;
                                continue;
                            }
                            if ($sourceId === EMPLOYEE_SOURCE_PRIMARY) {
                                $findByMatricula->bind_param('s', $employee['matricula']);
                                if (!$findByMatricula->execute()) {
                                    throw new RuntimeException('Falha ao conferir a matrícula atualizada.');
                                }
                                $principalMatriculaOwners = $findByMatricula->get_result()->fetch_all(MYSQLI_ASSOC);
                                if (count($principalMatriculaOwners) > 1
                                    || ($principalMatriculaOwners !== [] && (int)$principalMatriculaOwners[0]['id'] !== $mappedUserId)
                                ) {
                                    $sourceConflicts++;
                                    continue;
                                }
                                if (shouldPromoteUserToPrimaryMatricula(
                                    $sourceId,
                                    $mappedUserCpf,
                                    $employee['cpf'],
                                    (string)($sourceLink['usuario_matricula'] ?? ''),
                                    $employee['matricula']
                                )) {
                                    $promotePrimaryMatricula = $conn->prepare(
                                        'UPDATE usuarios SET matricula=? WHERE id=? AND cpf=?'
                                    );
                                    if (!$promotePrimaryMatricula) {
                                        throw new RuntimeException('Falha ao preparar a atualização da matrícula.');
                                    }
                                    $promotePrimaryMatricula->bind_param(
                                        'sis',
                                        $employee['matricula'],
                                        $mappedUserId,
                                        $employee['cpf']
                                    );
                                    if (!$promotePrimaryMatricula->execute()) {
                                        $promotePrimaryMatricula->close();
                                        throw new RuntimeException('Falha ao atualizar a matrícula do cadastro existente.');
                                    }
                                    if ($promotePrimaryMatricula->affected_rows > 0) {
                                        $principalMatriculasAtualizadas++;
                                    }
                                    $promotePrimaryMatricula->close();
                                }
                            }
                            $matched++;
                            continue;
                        }

                        $findByMatricula->bind_param('s', $employee['matricula']);
                        if (!$findByMatricula->execute()) {
                            throw new RuntimeException('Falha ao conferir matrícula existente.');
                        }
                        $matriculaUsers = $findByMatricula->get_result()->fetch_all(MYSQLI_ASSOC);
                        if (count($matriculaUsers) > 1) {
                            $sourceConflicts++;
                            continue;
                        }
                        $matriculaUser = $matriculaUsers[0] ?? null;
                        $userIdByMatricula = $matriculaUser['id'] ?? false;
                        $userCpfByMatricula = preg_replace('/\D+/', '', (string)($matriculaUser['cpf'] ?? '')) ?? '';
                        $findByCpf->bind_param('s', $employee['cpf']);
                        if (!$findByCpf->execute()) {
                            throw new RuntimeException('Falha ao conferir CPF existente.');
                        }
                        $usersByCpf = $findByCpf->get_result()->fetch_all(MYSQLI_ASSOC);
                        if (count($usersByCpf) > 1) {
                            $sourceConflicts++;
                            continue;
                        }
                        $userByCpf = $usersByCpf[0] ?? null;
                        $userIdByCpf = $userByCpf['id'] ?? false;
                        if (
                            $userIdByMatricula !== false
                            && $userIdByCpf !== false
                            && (int)$userIdByMatricula !== (int)$userIdByCpf
                        ) {
                            $sourceConflicts++;
                            continue;
                        }
                        if (
                            $userIdByMatricula !== false
                            && $userCpfByMatricula !== ''
                            && $userCpfByMatricula !== $employee['cpf']
                            && $userIdByCpf === false
                        ) {
                            $sourceConflicts++;
                            continue;
                        }
                        $existingUserId = $userIdByCpf !== false
                            ? $userIdByCpf
                            : (
                                $employee['fonte'] === 'Principal'
                                && ($userCpfByMatricula === '' || $userCpfByMatricula === $employee['cpf'])
                                    ? $userIdByMatricula
                                    : false
                            );
                        if ($existingUserId !== false) {
                            if ($userByCpf
                                && (int)$userByCpf['id'] === (int)$existingUserId
                                && shouldPromoteUserToPrimaryMatricula(
                                    $sourceId,
                                    (string)($userByCpf['cpf'] ?? ''),
                                    $employee['cpf'],
                                    (string)($userByCpf['matricula'] ?? ''),
                                    $employee['matricula']
                                )
                            ) {
                                $promotePrimaryMatricula = $conn->prepare(
                                    'UPDATE usuarios SET matricula=? WHERE id=? AND cpf=?'
                                );
                                if (!$promotePrimaryMatricula) {
                                    throw new RuntimeException('Falha ao preparar a atualização da matrícula.');
                                }
                                $promotePrimaryMatricula->bind_param(
                                    'sis',
                                    $employee['matricula'],
                                    $existingUserId,
                                    $employee['cpf']
                                );
                                if (!$promotePrimaryMatricula->execute()) {
                                    $promotePrimaryMatricula->close();
                                    throw new RuntimeException('Falha ao atualizar a matrícula do cadastro existente.');
                                }
                                if ($promotePrimaryMatricula->affected_rows > 0) {
                                    $principalMatriculasAtualizadas++;
                                }
                                $promotePrimaryMatricula->close();
                            }
                            if (!linkUserToEmployeeSource(
                                $conn,
                                $sourceId,
                                $employee['matricula'],
                                $employee['cpf'],
                                (int)$existingUserId,
                                (string)($employee['endereco'] ?? '')
                            )) {
                                $sourceConflicts++;
                                continue;
                            }
                            $matched++;
                            continue;
                        }

                        $findPending->bind_param('iss', $sourceId, $employee['matricula'], $employee['cpf']);
                        if (!$findPending->execute()) {
                            throw new RuntimeException('Falha ao conferir pendência existente.');
                        }
                        $pendingRecords = $findPending->get_result()->fetch_all(MYSQLI_ASSOC);
                        $pendingSelection = selectEmployeeSourcePendingRecord(
                            $pendingRecords,
                            $sourceId,
                            $employee['matricula']
                        );
                        if ($pendingSelection['superseded']) {
                            $principalPreferredDuplicates++;
                            $matched++;
                            continue;
                        }
                        $pendingRecord = $pendingSelection['record'];
                        if ($pendingRecord && !in_array($pendingRecord['status_validacao'], ['PENDENTE', 'REVISAR'], true)) {
                            $alreadyResolved++;
                            continue;
                        }
                        if (
                            $pendingRecord
                            && employeeSourcePendingId($pendingRecord) !== $sourceId
                        ) {
                            $principalPreferredDuplicates++;
                        }

                        $originParts = array_filter([$employee['setor'], $employee['estabelecimento']]);
                        $origin = implode(' | ', array_unique($originParts));
                        $suggestion = suggestDepartmentForUser($origin, $employee['cargo']);
                        $departmentSuggestion = $suggestion['department'];
                        $reviewStatus = $departmentSuggestion === 'REVISAR' ? 'REVISAR' : 'PENDENTE';
                        $source = $employee['fonte'] === 'Complementar'
                            ? 'Complementar | ' . mb_substr($origin !== '' ? $origin : 'Sem setor', 0, 245, 'UTF-8')
                            : ($origin !== '' ? $origin : 'Arquivo da fonte principal');
                        $employeeAddress = (string)($employee['endereco'] ?? '');
                        if ($pendingRecord) {
                            $pendingId = (int)$pendingRecord['id'];
                            $refreshPending->bind_param(
                                'ssssssssssssii',
                                $employee['cargo'],
                                $departmentSuggestion,
                                $source,
                                $suggestion['rule'],
                                $reviewStatus,
                                $employee['cpf'],
                                $employee['nome'],
                                $employee['email'],
                                $employee['setor'],
                                $employeeAddress,
                                $employee['data_admissao'],
                                $employee['matricula'],
                                $sourceId,
                                $pendingId
                            );
                            if (!$refreshPending->execute()) {
                                throw new RuntimeException('Falha ao atualizar funcionário pendente.');
                            }
                            $refreshed += $refreshPending->affected_rows > 0 ? 1 : 0;
                        } else {
                            $insertPending->bind_param(
                                'ssssssssssssi',
                                $employee['cargo'],
                                $departmentSuggestion,
                                $source,
                                $suggestion['rule'],
                                $reviewStatus,
                                $employee['cpf'],
                                $employee['matricula'],
                                $employee['nome'],
                                $employee['email'],
                                $employee['setor'],
                                $employeeAddress,
                                $employee['data_admissao'],
                                $sourceId
                            );
                            if (!$insertPending->execute()) {
                                throw new RuntimeException('Falha ao registrar funcionário pendente.');
                            }
                            $created += $insertPending->affected_rows > 0 ? 1 : 0;
                        }
                    }

                    $recentEmployeeFilter = $hasDataAdmissaoColumn
                        ? "u.data_admissao >= DATE_SUB(CURDATE(), INTERVAL 90 DAY)"
                        : '0 = 1';
                    $existingCandidates = $conn->query("SELECT u.id, u.cargo, u.setor, u.departamento_id, u.nome,
                        {$originExpression} AS centro_custo_nome, {$workplaceExpression} AS estabelecimento_nome,
                        vp.id AS pendencia_id
                        FROM usuarios u
                        LEFT JOIN usuarios_validacao_pendencias vp ON vp.usuario_id = u.id
                        WHERE u.funcionario = 1
                            AND (vp.id IS NULL OR vp.status_validacao IN ('PENDENTE','REVISAR'))
                            AND (($recentEmployeeFilter) OR u.departamento_id IS NULL)
                            AND NOT EXISTS (
                                SELECT 1 FROM usuarios_validacao_pendencias pending_rh
                                WHERE pending_rh.rh_matricula = u.matricula
                                    AND pending_rh.status_validacao IN ('PENDENTE','REVISAR')
                            )");
                    if (!$existingCandidates) {
                        throw new RuntimeException('Falha ao carregar funcionários já cadastrados para validação.');
                    }
                    $insertExisting = $conn->prepare("INSERT IGNORE INTO usuarios_validacao_pendencias
                        (usuario_id, cargo_atual, cargo_sugerido, departamento_atual_id, departamento_sugerido, origem, regra_classificacao, tipo_pendencia, status_validacao)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    $updateExisting = $conn->prepare("UPDATE usuarios_validacao_pendencias
                        SET cargo_atual=?, cargo_sugerido=?, departamento_atual_id=?, departamento_sugerido=?,
                            origem=?, regra_classificacao=?, status_validacao=?
                        WHERE id=? AND status_validacao IN ('PENDENTE','REVISAR')");
                    if (!$insertExisting || !$updateExisting) {
                        throw new RuntimeException('Falha ao preparar a validação dos cadastros existentes.');
                    }
                    while ($candidate = $existingCandidates->fetch_assoc()) {
                        $originParts = array_filter([
                            trim((string)($candidate['centro_custo_nome'] ?? '')),
                            trim((string)($candidate['setor'] ?? '')),
                            trim((string)($candidate['estabelecimento_nome'] ?? '')),
                        ]);
                        $origin = implode(' | ', array_unique($originParts));
                        $suggestion = suggestDepartmentForUser($origin, $candidate['cargo'] ?? '');
                        $isCorrection = $candidate['departamento_id'] === null;
                        if ($isCorrection && $suggestion['department'] === 'REVISAR') {
                            continue;
                        }
                        $status = $suggestion['department'] === 'REVISAR' ? 'REVISAR' : 'PENDENTE';
                        $type = $isCorrection ? 'CORRECAO' : 'NOVO';
                        $cargo = trim((string)($candidate['cargo'] ?? ''));
                        $source = $origin !== '' ? $origin : 'Cadastro/RH';
                        $departmentId = $candidate['departamento_id'] === null ? null : (int)$candidate['departamento_id'];
                        if (!empty($candidate['pendencia_id'])) {
                            $pendingId = (int)$candidate['pendencia_id'];
                            $updateExisting->bind_param(
                                'ssissssi',
                                $cargo,
                                $cargo,
                                $departmentId,
                                $suggestion['department'],
                                $source,
                                $suggestion['rule'],
                                $status,
                                $pendingId
                            );
                            if (!$updateExisting->execute()) {
                                throw new RuntimeException('Falha ao atualizar pendência de cadastro existente.');
                            }
                        } else {
                            $candidateId = (int)$candidate['id'];
                            $insertExisting->bind_param(
                                'ississsss',
                                $candidateId,
                                $cargo,
                                $cargo,
                                $departmentId,
                                $suggestion['department'],
                                $source,
                                $suggestion['rule'],
                                $type,
                                $status
                            );
                            if (!$insertExisting->execute()) {
                                throw new RuntimeException('Falha ao registrar pendência de cadastro existente.');
                            }
                            $created += $insertExisting->affected_rows > 0 ? 1 : 0;
                        }
                    }
                    $insertExisting->close();
                    $updateExisting->close();
                    $findByMatricula->close();
                    $findByCpf->close();
                    $findPending->close();
                    $insertPending->close();
                    $refreshPending->close();
                    $findSourceLink->close();
                    if (!$uploadedSecondaryFile) {
                        $markSecondaryFileScan = $conn->prepare("INSERT INTO usuarios_validacao_source_scan
                            (id, secondary_path, secondary_size, secondary_modified,
                             primary_path, primary_size, primary_modified,
                             primary_terminated_path, primary_terminated_size, primary_terminated_modified)
                            VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                            ON DUPLICATE KEY UPDATE secondary_path=VALUES(secondary_path),
                                secondary_size=VALUES(secondary_size),
                                secondary_modified=VALUES(secondary_modified),
                                primary_path=VALUES(primary_path),
                                primary_size=VALUES(primary_size),
                                primary_modified=VALUES(primary_modified),
                                primary_terminated_path=VALUES(primary_terminated_path),
                                primary_terminated_size=VALUES(primary_terminated_size),
                                primary_terminated_modified=VALUES(primary_terminated_modified),
                                processado_em=CURRENT_TIMESTAMP");
                        if (!$markSecondaryFileScan) {
                            throw new RuntimeException('Não foi possível registrar a varredura da planilha complementar.');
                        }
                        $secondaryPath = $secondaryFileMetadata['path'];
                        $secondarySize = (int)$secondaryFileMetadata['size'];
                        $secondaryModified = (int)$secondaryFileMetadata['modified'];
                        $principalPath = (string)$principalFileMetadata['path'];
                        $principalSize = (int)$principalFileMetadata['size'];
                        $principalModified = (int)$principalFileMetadata['modified'];
                        $dismissedPath = (string)$principalDismissedFileMetadata['path'];
                        $dismissedSize = (int)$principalDismissedFileMetadata['size'];
                        $dismissedModified = (int)$principalDismissedFileMetadata['modified'];
                        $markSecondaryFileScan->bind_param(
                            'siisiisii',
                            $secondaryPath,
                            $secondarySize,
                            $secondaryModified,
                            $principalPath,
                            $principalSize,
                            $principalModified,
                            $dismissedPath,
                            $dismissedSize,
                            $dismissedModified
                        );
                        if (!$markSecondaryFileScan->execute()) {
                            $markSecondaryFileScan->close();
                            throw new RuntimeException('Falha ao registrar a varredura da planilha complementar: ' . $conn->error);
                        }
                        $markSecondaryFileScan->close();
                    }
                    $conn->commit();
                    $transactionStarted = false;
                    $pendingAfterDetectionResult = $conn->query("SELECT COUNT(*) AS total
                        FROM usuarios_validacao_pendencias
                        WHERE status_validacao IN ('PENDENTE','REVISAR')");
                    if (!$pendingAfterDetectionResult) {
                        error_log('Could not count pending employee validations after detection: ' . $conn->error);
                        $pendingAfterDetection = null;
                    } else {
                        $pendingAfterDetection = (int)($pendingAfterDetectionResult->fetch_assoc()['total'] ?? 0);
                        $pendingAfterDetectionResult->free();
                    }
                    $offboardingPendingAfterScan = null;
                    if (!$uploadedSecondaryFile) {
                        $offboardingPendingResult = $conn->query("SELECT COUNT(*) AS total
                            FROM usuarios_desligamento_pendencias
                            WHERE status='PENDENTE'");
                        if ($offboardingPendingResult) {
                            $offboardingPendingAfterScan = (int)($offboardingPendingResult->fetch_assoc()['total'] ?? 0);
                            $offboardingPendingResult->free();
                        } else {
                            error_log('Could not count pending employee offboarding reviews: ' . $conn->error);
                        }
                    }
                    $message = 'Verificação concluída: ' . $created . ' novo(s) registro(s) identificado(s), '
                        . $refreshed . ' pendência(s) atualizada(s) e '
                        . $matched . ' funcionário(s) já cadastrado(s). ';
                    $message .= $pendingAfterDetection === null
                        ? 'Não foi possível consultar o total atual da fila. '
                        : $pendingAfterDetection . ' pendência(s) permanecem na fila aguardando conferência. ';
                    $message .= $uploadedSecondaryFile
                    ? 'Planilha enviada: ' . count($secondaryEmployees) . ' temporário(s) ('
                            . $secondaryFileMetadata['name'] . '). '
                        : 'Fontes consultadas: ' . count($principalEmployees) . ' registros principais e '
                            . count($secondaryEmployees) . ' temporário(s) (arquivo mais recente: '
                            . $secondaryFileMetadata['name'] . '). ';
                    if (!$uploadedSecondaryFile) {
                        $message .= $principalMatriculasAtualizadas . ' matrícula(s) principal(is) atualizada(s). ';
                    }
                    if ($uploadedSecondaryFile) {
                        $message .= 'A revisão de desligamentos não foi executada porque foi enviada somente a planilha complementar; use a varredura completa para comparar as fontes. ';
                    } elseif ($offboardingPendingAfterScan === null) {
                        $message .= 'Não foi possível consultar a fila de revisão de desligamentos. ';
                    } else {
                        $message .= $automaticallyDeactivated . ' conta(s) inativada(s) por constarem na lista de desligamentos; '
                            . $offboardingQueued . ' funcionário(s) incluído(s) para revisão manual e '
                            . $offboardingPendingAfterScan . ' pendência(s) aguardam revisão. ';
                    }
                    $message .= 'Na planilha complementar: ' . $secondaryImportStats['rows_with_data'] . ' linha(s) com dados, '
                        . $secondaryImportStats['valid_rows'] . ' registro(s) válido(s) e '
                        . $secondaryImportStats['skipped_rows'] . ' ignorado(s) por CPF, matrícula ou nome ausente/inválido. ';
                    $message .= $alreadyResolved . ' com validação anteriormente concluída. ';
                    if ($sourceConflicts > 0) {
                        $message .= $sourceConflicts . ' registro(s) com conflito de identificadores ou origem foram ignorados para evitar misturar cadastros. ';
                    }
                    if ($principalPreferredDuplicates > 0) {
                        $message .= $principalPreferredDuplicates . ' duplicidade(s) entre fontes resolvida(s) em favor do cadastro principal. ';
                    }
                    $message .= 'Nenhuma conta foi criada.';
                    $validationScanSummary = [
                        'created' => $created,
                        'reference_mode' => false,
                        'matched' => $matched,
                        'pending' => $pendingAfterDetection,
                        'refreshed' => $refreshed,
                        'principal_count' => count($principalEmployees),
                        'secondary_count' => count($secondaryEmployees),
                        'uploaded_secondary' => $uploadedSecondaryFile,
                        'secondary_filename' => $secondaryFileMetadata['name'],
                        'principal_matriculas_atualizadas' => $principalMatriculasAtualizadas,
                        'automatic_deactivations' => $automaticallyDeactivated,
                        'offboarding_queued' => $offboardingQueued,
                        'offboarding_pending' => $offboardingPendingAfterScan,
                        'secondary_rows' => (int)$secondaryImportStats['rows_with_data'],
                        'secondary_valid' => (int)$secondaryImportStats['valid_rows'],
                        'secondary_skipped' => (int)$secondaryImportStats['skipped_rows'],
                        'already_resolved' => $alreadyResolved,
                        'source_conflicts' => $sourceConflicts,
                        'principal_preferred_duplicates' => $principalPreferredDuplicates,
                    ];
                    $validationScanCompleted = true;
                } catch (Throwable $exception) {
                    if (!empty($transactionStarted)) {
                        $conn->rollback();
                    }
                    error_log('HR employee validation detection failed: ' . $exception->getMessage());
                    $message = 'Não foi possível concluir a varredura: ' . $exception->getMessage();
                }
            }
        } elseif ($action === 'resolve_offboarding_bulk') {
            $offboardingIds = array_values(array_unique(array_filter(
                array_map('intval', $_POST['offboarding_ids'] ?? []),
                static fn(int $id): bool => $id > 0
            )));
            if ($offboardingIds === []) {
                $message = 'Selecione pelo menos um funcionário para inativar.';
            } elseif (!$validationTablesReady) {
                $message = 'A fila de revisão de desligamentos não está disponível.';
            } elseif (!$statusHistoryReady) {
                $message = 'O histórico de status não está disponível; nenhuma conta foi alterada.';
            } else {
                $conn->begin_transaction();
                try {
                    $offboardingStmt = $conn->prepare("SELECT p.id AS pendencia_id, p.status, p.motivo,
                            u.id, u.login, u.nome, u.ativo
                        FROM usuarios_desligamento_pendencias p
                        JOIN usuarios u ON u.id = p.usuario_id
                        WHERE p.id = ? FOR UPDATE");
                    $deactivateUser = $conn->prepare('UPDATE usuarios SET ativo=0 WHERE id=? AND ativo=1');
                    $resolveOffboarding = $conn->prepare("UPDATE usuarios_desligamento_pendencias
                        SET status='DESATIVADO', resolvido_por=?, resolvido_em=NOW()
                        WHERE id=? AND status='PENDENTE'");
                    if (!$offboardingStmt || !$deactivateUser || !$resolveOffboarding) {
                        throw new RuntimeException('Falha ao preparar a inativação em massa.');
                    }

                    $deactivatedCount = 0;
                    $resolvedCount = 0;
                    foreach ($offboardingIds as $offboardingId) {
                        $offboardingStmt->bind_param('i', $offboardingId);
                        if (!$offboardingStmt->execute()) {
                            throw new RuntimeException('Falha ao carregar uma pendência selecionada.');
                        }
                        $offboarding = $offboardingStmt->get_result()->fetch_assoc();
                        if (!$offboarding || $offboarding['status'] !== 'PENDENTE') {
                            throw new RuntimeException('Uma das pendências selecionadas já foi concluída ou não está mais disponível. Atualize a página; nenhuma conta foi alterada.');
                        }

                        if ((int)$offboarding['ativo'] === 1) {
                            $reason = 'Desligamento confirmado em massa pelo RH após revisão: '
                                . (string)($offboarding['motivo'] ?? 'pendência de desligamento') . '.';
                            if (!recordUserStatusChange(
                                $conn,
                                $offboarding,
                                0,
                                $current_user_id,
                                $current_user_name,
                                $reason
                            )) {
                                throw new RuntimeException('Falha ao registrar o histórico de um funcionário. Nenhuma conta foi alterada.');
                            }
                            $offboardingUserId = (int)$offboarding['id'];
                            $deactivateUser->bind_param('i', $offboardingUserId);
                            if (!$deactivateUser->execute() || $deactivateUser->affected_rows !== 1) {
                                throw new RuntimeException('O status de um funcionário mudou durante a revisão. Nenhuma conta foi alterada.');
                            }
                            $deactivatedCount++;
                        }

                        $resolveOffboarding->bind_param('ii', $current_user_id, $offboardingId);
                        if (!$resolveOffboarding->execute() || $resolveOffboarding->affected_rows !== 1) {
                            throw new RuntimeException('Não foi possível concluir uma das pendências. Nenhuma conta foi alterada.');
                        }
                        $resolvedCount++;
                    }

                    $offboardingStmt->close();
                    $deactivateUser->close();
                    $resolveOffboarding->close();
                    $conn->commit();
                    $message = $deactivatedCount . ' conta(s) inativada(s) e '
                        . $resolvedCount . ' pendência(s) concluída(s). O histórico foi registrado.';
                } catch (Throwable $exception) {
                    $conn->rollback();
                    error_log('Bulk employee offboarding review failed: ' . $exception->getMessage());
                    $message = 'Não foi possível concluir a inativação em massa. ' . $exception->getMessage();
                }
            }
        } elseif ($action === 'resolve_offboarding') {
            $offboardingId = (int)($_POST['offboarding_id'] ?? 0);
            $resolution = (string)($_POST['resolution'] ?? '');
            if ($offboardingId <= 0 || !in_array($resolution, ['deactivate', 'keep'], true)) {
                $message = 'A ação de revisão do desligamento é inválida.';
            } elseif (!$validationTablesReady) {
                $message = 'A fila de revisão de desligamentos não está disponível.';
            } else {
                $conn->begin_transaction();
                try {
                    $offboardingStmt = $conn->prepare("SELECT p.status, p.motivo, u.id, u.login, u.nome, u.ativo
                        FROM usuarios_desligamento_pendencias p
                        JOIN usuarios u ON u.id = p.usuario_id
                        WHERE p.id = ?
                        FOR UPDATE");
                    if (!$offboardingStmt) {
                        throw new RuntimeException('Falha ao carregar a revisão de desligamento.');
                    }
                    $offboardingStmt->bind_param('i', $offboardingId);
                    if (!$offboardingStmt->execute()) {
                        throw new RuntimeException('Falha ao consultar a revisão de desligamento.');
                    }
                    $offboarding = $offboardingStmt->get_result()->fetch_assoc();
                    $offboardingStmt->close();
                    if (!$offboarding || $offboarding['status'] !== 'PENDENTE') {
                        throw new RuntimeException('Esta revisão já foi concluída ou não está mais disponível.');
                    }

                    $resolutionStatus = $resolution === 'deactivate' ? 'DESATIVADO' : 'MANTIDO';
                    if ($resolution === 'deactivate' && (int)$offboarding['ativo'] === 1) {
                        if (!$statusHistoryReady || !recordUserStatusChange(
                            $conn,
                            $offboarding,
                            0,
                            $current_user_id,
                            $current_user_name,
                            'Desligamento confirmado pelo RH após revisão: ' . (string)($offboarding['motivo'] ?? 'pendência de desligamento') . '.'
                        )) {
                            throw new RuntimeException('Falha ao registrar o histórico da desativação.');
                        }
                        $deactivateUser = $conn->prepare('UPDATE usuarios SET ativo=0 WHERE id=? AND ativo=1');
                        if (!$deactivateUser) {
                            throw new RuntimeException('Falha ao preparar a desativação do funcionário.');
                        }
                        $offboardingUserId = (int)$offboarding['id'];
                        $deactivateUser->bind_param('i', $offboardingUserId);
                        if (!$deactivateUser->execute() || $deactivateUser->affected_rows !== 1) {
                            $deactivateUser->close();
                            throw new RuntimeException('O status do funcionário mudou durante a revisão. Atualize a página e tente novamente.');
                        }
                        $deactivateUser->close();
                    }

                    $resolveOffboarding = $conn->prepare("UPDATE usuarios_desligamento_pendencias
                        SET status=?, resolvido_por=?, resolvido_em=NOW()
                        WHERE id=? AND status='PENDENTE'");
                    if (!$resolveOffboarding) {
                        throw new RuntimeException('Falha ao preparar a conclusão da revisão.');
                    }
                    $resolveOffboarding->bind_param('sii', $resolutionStatus, $current_user_id, $offboardingId);
                    if (!$resolveOffboarding->execute() || $resolveOffboarding->affected_rows !== 1) {
                        $resolveOffboarding->close();
                        throw new RuntimeException('Não foi possível concluir a revisão. Atualize a página e tente novamente.');
                    }
                    $resolveOffboarding->close();
                    $conn->commit();
                    $message = $resolution === 'deactivate'
                        ? 'Desligamento confirmado. A conta foi desativada e o histórico foi registrado.'
                        : 'Funcionário mantido ativo. A pendência foi encerrada sem alterar a conta.';
                } catch (Throwable $exception) {
                    $conn->rollback();
                    error_log('Employee offboarding review failed: ' . $exception->getMessage());
                    $message = 'Não foi possível concluir a revisão do desligamento. ' . $exception->getMessage();
                }
            }
        } elseif ($action === 'approve_validation') {
            $ids = array_values(array_unique(array_filter(array_map('intval', $_POST['validation_ids'] ?? []), static fn($id) => $id > 0)));
            if ($ids === []) {
                $message = 'Selecione pelo menos um funcionário pendente.';
            } else {
                $conn->begin_transaction();
                try {
                    $placeholders = implode(',', array_fill(0, count($ids), '?'));
                    $types = str_repeat('i', count($ids));
                    $stmt = $conn->prepare("SELECT vp.*, COALESCE(u.nome, vp.rh_nome) AS nome,
                        u.id AS matched_user_id, u.setor AS usuario_setor
                        FROM usuarios_validacao_pendencias vp
                        LEFT JOIN usuarios u ON u.id = vp.usuario_id
                        WHERE vp.id IN ($placeholders) AND vp.status_validacao IN ('PENDENTE','REVISAR')
                            AND NOT (
                                vp.rh_fonte_id = " . EMPLOYEE_SOURCE_SECONDARY . "
                                AND (
                                    EXISTS (
                                        SELECT 1
                                        FROM usuarios_validacao_pendencias principal_pending
                                        WHERE principal_pending.rh_fonte_id = " . EMPLOYEE_SOURCE_PRIMARY . "
                                          AND principal_pending.rh_cpf = vp.rh_cpf
                                          AND principal_pending.status_validacao IN ('PENDENTE','REVISAR','APROVADO')
                                    )
                                    OR EXISTS (
                                        SELECT 1
                                        FROM usuarios_fontes_cadastro principal_link
                                        WHERE principal_link.fonte_id = " . EMPLOYEE_SOURCE_PRIMARY . "
                                          AND principal_link.cpf = vp.rh_cpf
                                    )
                                )
                            )
                        FOR UPDATE");
                    if (!$stmt) {
                        throw new RuntimeException('Falha ao preparar a fila de validação.');
                    }
                    $stmt->bind_param($types, ...$ids);
                    if (!$stmt->execute()) {
                        throw new RuntimeException('Falha ao carregar funcionários selecionados.');
                    }
                    $pendingRows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
                    $stmt->close();
                    if (count($pendingRows) !== count($ids)) {
                        throw new RuntimeException('Uma ou mais pendências duplicadas foram ignoradas em favor da fonte principal ou já não estão disponíveis.');
                    }
                    $updateUser = $conn->prepare('UPDATE usuarios SET cargo = ?, setor = ?, departamento_id = ? WHERE id = ?');
                    $findDepartmentName = $conn->prepare('SELECT nome FROM departamentos WHERE id = ? LIMIT 1');
                    $findSourceUser = $conn->prepare('SELECT usuario_id, cpf FROM usuarios_fontes_cadastro WHERE fonte_id = ? AND matricula = ? LIMIT 1');
                    $findByMatricula = $conn->prepare('SELECT id, cpf FROM usuarios WHERE matricula = ? LIMIT 1');
                    $findByCpf = $conn->prepare("SELECT u.id
                        FROM usuarios u
                        LEFT JOIN usuarios_fontes_cadastro principal_link
                            ON principal_link.usuario_id = u.id AND principal_link.fonte_id = " . EMPLOYEE_SOURCE_PRIMARY . "
                        WHERE u.cpf = ?
                        ORDER BY (principal_link.usuario_id IS NOT NULL) DESC, (u.ativo = 1) DESC, u.id ASC
                        LIMIT 1");
                    $findByLogin = $conn->prepare('SELECT id FROM usuarios WHERE login = ? LIMIT 1');
                    $updatePending = $conn->prepare("UPDATE usuarios_validacao_pendencias
                        SET usuario_id=?, status_validacao='APROVADO', data_validacao=NOW(), usuario_validacao=?
                        WHERE id=?");
                    $audit = $conn->prepare('INSERT INTO usuarios_validacao_auditoria (pendencia_id, usuario_id, administrador_id, departamento_anterior_id, departamento_aprovado_id, cargo_anterior, cargo_aprovado, regra_classificacao) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
                    if (!$updateUser || !$findDepartmentName || !$findSourceUser || !$findByMatricula || !$findByCpf || !$findByLogin || !$updatePending || !$audit) {
                        throw new RuntimeException('Falha ao preparar a criação e auditoria das contas.');
                    }
                    $markSecondaryEmployment = $hasEmploymentTypeColumn
                        ? $conn->prepare("UPDATE usuarios SET vinculo_empregaticio='Temporário - Complementar' WHERE id=?")
                        : null;
                    if ($hasEmploymentTypeColumn && !$markSecondaryEmployment) {
                        throw new RuntimeException('Falha ao preparar a identificação do vínculo temporário complementar.');
                    }
                    $createdAccounts = 0;
                    $updatedAccounts = 0;
                    foreach ($pendingRows as $pending) {
                        $departmentId = getDepartmentIdByName($conn, trim((string)($_POST['department_' . $pending['id']] ?? $pending['departamento_sugerido'])));
                        if ($departmentId <= 0) {
                            throw new RuntimeException('Selecione um departamento válido para cada funcionário.');
                        }
                        $findDepartmentName->bind_param('i', $departmentId);
                        if (!$findDepartmentName->execute()) {
                            throw new RuntimeException('Falha ao conferir o departamento do funcionário.');
                        }
                        $departmentName = (string)($findDepartmentName->get_result()->fetch_assoc()['nome'] ?? '');
                        $cargoApproved = trim((string)($_POST['cargo_' . $pending['id']] ?? $pending['cargo_sugerido']));
                        if ($cargoApproved === '') {
                            throw new RuntimeException('Informe o cargo de cada funcionário.');
                        }
                        $sectorApproved = trim((string)($_POST['setor_' . $pending['id']] ?? $pending['rh_setor'] ?? $pending['usuario_setor'] ?? ''));
                        $employeeName = trim((string)($pending['nome'] ?? $pending['rh_nome'] ?? ''));
                        $employeeCpf = preg_replace('/\D+/', '', (string)($pending['rh_cpf'] ?? '')) ?? '';
                        $employeeMatricula = trim((string)($pending['rh_matricula'] ?? ''));
                        $employeeEmail = trim((string)($pending['rh_email'] ?? ''));
                        $userId = (int)($pending['matched_user_id'] ?? $pending['usuario_id'] ?? 0);
                        $pendingSourceId = (int)($pending['rh_fonte_id'] ?? 0);
                        $sourceId = in_array($pendingSourceId, [EMPLOYEE_SOURCE_PRIMARY, EMPLOYEE_SOURCE_SECONDARY], true)
                            ? $pendingSourceId
                            : (str_starts_with((string)($pending['origem'] ?? ''), 'Complementar | ')
                                ? EMPLOYEE_SOURCE_SECONDARY
                                : EMPLOYEE_SOURCE_PRIMARY);

                        if ($userId <= 0 && $employeeMatricula !== '') {
                            $findSourceUser->bind_param('is', $sourceId, $employeeMatricula);
                            if (!$findSourceUser->execute()) {
                                throw new RuntimeException('Falha ao conferir matrícula vinculada à fonte durante a aprovação.');
                            }
                            $sourceUser = $findSourceUser->get_result()->fetch_assoc();
                            if ($sourceUser) {
                                $sourceCpf = preg_replace('/\D+/', '', (string)($sourceUser['cpf'] ?? '')) ?? '';
                                if ($sourceCpf !== '' && $employeeCpf !== '' && $sourceCpf !== $employeeCpf) {
                                    throw new RuntimeException('A matrícula desta fonte já está vinculada a outro CPF.');
                                }
                                $userId = (int)$sourceUser['usuario_id'];
                            }
                        }

                        if ($userId <= 0 && strlen($employeeCpf) === 11) {
                            $findByCpf->bind_param('s', $employeeCpf);
                            if (!$findByCpf->execute()) {
                                throw new RuntimeException('Falha ao conferir CPF durante a aprovação.');
                            }
                            $userId = (int)($findByCpf->get_result()->fetch_column() ?: 0);
                        }
                        if ($userId <= 0 && $sourceId === EMPLOYEE_SOURCE_PRIMARY && $employeeMatricula !== '') {
                            $findByMatricula->bind_param('s', $employeeMatricula);
                            if (!$findByMatricula->execute()) {
                                throw new RuntimeException('Falha ao conferir matrícula durante a aprovação.');
                            }
                            $principalUserByMatricula = $findByMatricula->get_result()->fetch_assoc();
                            $principalUserCpf = preg_replace('/\D+/', '', (string)($principalUserByMatricula['cpf'] ?? '')) ?? '';
                            if ($principalUserByMatricula && $principalUserCpf !== '' && $principalUserCpf !== $employeeCpf) {
                                throw new RuntimeException('A matrícula já pertence a outra pessoa. Confira o CPF antes de aprovar.');
                            }
                            $userId = (int)($principalUserByMatricula['id'] ?? 0);
                        }
                        if ($userId > 0 && $employeeMatricula !== '') {
                            $findByMatricula->bind_param('s', $employeeMatricula);
                            if (!$findByMatricula->execute()) {
                                throw new RuntimeException('Falha ao conferir matrícula durante a aprovação.');
                            }
                            $approvalUserByMatricula = $findByMatricula->get_result()->fetch_assoc();
                            if (
                                $approvalUserByMatricula
                                && (int)$approvalUserByMatricula['id'] !== $userId
                                && ($approvalUserByMatricula['cpf'] ?? '') !== $employeeCpf
                            ) {
                                throw new RuntimeException('A matrícula já pertence a outra pessoa. Confira CPF e fonte antes de aprovar.');
                            }
                        }

                        $departmentBefore = $pending['departamento_atual_id'] === null
                            ? null
                            : (int)$pending['departamento_atual_id'];
                        $cargoBefore = (string)($pending['cargo_atual'] ?? '');
                        $createdNewAccount = false;
                        if ($userId > 0) {
                            $updateUser->bind_param('ssii', $cargoApproved, $sectorApproved, $departmentId, $userId);
                            if (!$updateUser->execute()) {
                                throw new RuntimeException('Falha ao atualizar os dados do funcionário.');
                            }
                            $updatedAccounts++;
                        } else {
                            if ($employeeName === '' || strlen($employeeCpf) !== 11 || $employeeMatricula === '') {
                                throw new RuntimeException('Os dados de matrícula, CPF ou nome estão incompletos no arquivo do RH.');
                            }
                            $login = employeeSourceLogin($employeeMatricula, $sourceId);
                            if ($login === '' || strlen($login) > 50) {
                                throw new RuntimeException('A matrícula não pode ser usada como login. Verifique o cadastro no RH.');
                            }
                            $findByLogin->bind_param('s', $login);
                            if (!$findByLogin->execute()) {
                                throw new RuntimeException('Falha ao conferir disponibilidade do login.');
                            }
                            if ($findByLogin->get_result()->fetch_assoc()) {
                                throw new RuntimeException('Já existe uma conta usando o login gerado para uma matrícula pendente.');
                            }

                            $email = $employeeEmail !== '' ? $employeeEmail : $employeeCpf . '@intranet.local';
                            if (strlen($email) > 100) {
                                throw new RuntimeException('O e-mail do funcionário excede o limite permitido.');
                            }
                            $passwordHash = password_hash($employeeCpf, PASSWORD_DEFAULT);
                            if ($passwordHash === false) {
                                throw new RuntimeException('Não foi possível gerar a senha inicial.');
                            }
                            $defaultPermissionsJson = json_encode(
                                defaultRhModulePermissionsForUser(1, $sectorApproved, $cargoApproved, $departmentName),
                                JSON_UNESCAPED_UNICODE
                            );
                            if ($defaultPermissionsJson === false) {
                                throw new RuntimeException('Não foi possível preparar as permissões iniciais da conta.');
                            }
                            if ($hasDataAdmissaoColumn) {
                                $createUser = $conn->prepare('INSERT INTO usuarios
                                    (login, nome, email, senha, ativo, nivel, departamento_id, permissions, matricula, funcionario, cpf, cargo, setor, data_admissao)
                                    VALUES (?, ?, ?, ?, 1, 1, ?, ?, ?, 1, ?, ?, ?, ?)');
                                if (!$createUser) {
                                    throw new RuntimeException('Falha ao preparar a nova conta.');
                                }
                                $admissionDate = $pending['rh_data_admissao'] ?: null;
                                $createUser->bind_param(
                                    'ssssissssss',
                                    $login,
                                    $employeeName,
                                    $email,
                                    $passwordHash,
                                    $departmentId,
                                    $defaultPermissionsJson,
                                    $employeeMatricula,
                                    $employeeCpf,
                                    $cargoApproved,
                                    $sectorApproved,
                                    $admissionDate
                                );
                            } else {
                                $createUser = $conn->prepare('INSERT INTO usuarios
                                    (login, nome, email, senha, ativo, nivel, departamento_id, permissions, matricula, funcionario, cpf, cargo, setor)
                                    VALUES (?, ?, ?, ?, 1, 1, ?, ?, ?, 1, ?, ?, ?)');
                                if (!$createUser) {
                                    throw new RuntimeException('Falha ao preparar a nova conta.');
                                }
                                $createUser->bind_param(
                                    'ssssisssss',
                                    $login,
                                    $employeeName,
                                    $email,
                                    $passwordHash,
                                    $departmentId,
                                    $defaultPermissionsJson,
                                    $employeeMatricula,
                                    $employeeCpf,
                                    $cargoApproved,
                                    $sectorApproved
                                );
                            }
                            if (!$createUser->execute()) {
                                $createUser->close();
                                throw new RuntimeException('Falha ao criar a conta ativa do funcionário.');
                            }
                            $userId = (int)$createUser->insert_id;
                            $createUser->close();
                            $createdAccounts++;
                            $createdNewAccount = true;
                        }
                        if ($createdNewAccount && $markSecondaryEmployment && $sourceId === EMPLOYEE_SOURCE_SECONDARY) {
                            $markSecondaryEmployment->bind_param('i', $userId);
                            if (!$markSecondaryEmployment->execute()) {
                                throw new RuntimeException('Falha ao marcar o vínculo temporário complementar.');
                            }
                        }

                        $updatePending->bind_param('iii', $userId, $current_user_id, $pending['id']);
                        if (!$updatePending->execute()) {
                            throw new RuntimeException('Falha ao finalizar a pendência.');
                        }
                        $audit->bind_param(
                            'iiiiisss',
                            $pending['id'],
                            $userId,
                            $current_user_id,
                            $departmentBefore,
                            $departmentId,
                            $cargoBefore,
                            $cargoApproved,
                            $pending['regra_classificacao']
                        );
                        if (!$audit->execute()) {
                            throw new RuntimeException('Falha ao registrar a auditoria da validação.');
                        }
                        if ($employeeMatricula !== '') {
                            if (!linkUserToEmployeeSource(
                                $conn,
                                $sourceId,
                                $employeeMatricula,
                                $employeeCpf,
                                $userId,
                                (string)($pending['rh_endereco'] ?? '')
                            )) {
                                throw new RuntimeException('A matrícula dessa fonte já está vinculada a outra conta.');
                            }
                        }
                    }
                    $updateUser->close();
                    if ($markSecondaryEmployment) {
                        $markSecondaryEmployment->close();
                    }
                    $findSourceUser->close();
                    $findDepartmentName->close();
                    $findByMatricula->close();
                    $findByCpf->close();
                    $findByLogin->close();
                    $updatePending->close();
                    $audit->close();
                    $conn->commit();
                    $message = $createdAccounts . ' conta(s) ativa(s) criada(s), '
                        . $updatedAccounts . ' cadastro(s) atualizado(s), com auditoria registrada.';
                } catch (Throwable $exception) {
                    $conn->rollback();
                    error_log('HR employee validation approval failed: ' . $exception->getMessage());
                    $message = 'A aprovação foi cancelada. Nenhuma alteração foi aplicada; revise os dados e tente novamente.';
                }
            }
        } elseif ($action === 'reject_validation') {
            $ids = array_values(array_unique(array_filter(array_map('intval', $_POST['validation_ids'] ?? []), static fn($id) => $id > 0)));
            if ($ids !== []) {
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $stmt = $conn->prepare("UPDATE usuarios_validacao_pendencias SET status_validacao='REJEITADO', data_validacao=NOW(), usuario_validacao=? WHERE id IN ($placeholders) AND status_validacao IN ('PENDENTE','REVISAR')");
                $params = array_merge([$current_user_id], $ids);
                $stmt->bind_param('i' . str_repeat('i', count($ids)), ...$params);
                $stmt->execute();
                $message = $stmt->affected_rows . ' pendência(s) rejeitada(s).';
                $stmt->close();
            }
        } elseif ($action === 'create') {
            $login = trim($_POST['login'] ?? '');
            $nome = trim($_POST['nome'] ?? '');
            $email = trim($_POST['email'] ?? '');
            $senha = $_POST['senha'] ?? '';
            $matricula = trim($_POST['matricula'] ?? '');
            $nivel = intval($_POST['nivel'] ?? 1);
            $departamento_id = isset($_POST['departamento_id']) && $_POST['departamento_id'] !== '' ? intval($_POST['departamento_id']) : null;
            $ativo = isset($_POST['ativo']) ? 1 : 0;
            $is_admin = isset($_POST['is_admin']) ? 1 : 0;
            if ($is_admin) {
                $nivel = 5;
            }

            if ($login === '' || $nome === '' || $email === '' || $senha === '') {
                $message = 'Por favor, preencha todos os campos obrigatórios.';
            } else {
                // Verificar duplicidade de login / email / matrícula
                $stmt = $conn->prepare("SELECT COUNT(*) as total FROM usuarios WHERE login = ? OR email = ? OR (? <> '' AND matricula = ?)");
                $stmt->bind_param('ssss', $login, $email, $matricula, $matricula);
                $stmt->execute();
                $r = $stmt->get_result()->fetch_assoc();
                $stmt->close();

                if ($r['total'] > 0) {
                    $message = 'Login, email ou matrícula já existe.';
                } else {
                    $funcionario = isFuncionarioLevel($nivel) ? 1 : 0;
                    $permissions = resolvePermissionsForUser($_POST['permissions'] ?? [], $nivel);
                    $permissions_json = json_encode($permissions, JSON_UNESCAPED_UNICODE);
                    $login_alias = buildNameAlias($nome);
                    if ($login_alias === '') {
                        $login_alias = null;
                    }

                    $initialSupervisorConfigured = $nivel === 4 ? 1 : 0;
                    $stmt = $conn->prepare("INSERT INTO usuarios (login, nome, email, senha, nivel, ativo, departamento_id, permissions, matricula, funcionario, login_alias, aprovacao_inicial_configurada) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    $stmt->bind_param('ssssiiissisi', $login, $nome, $email, $senha, $nivel, $ativo, $departamento_id, $permissions_json, $matricula, $funcionario, $login_alias, $initialSupervisorConfigured);
                    if (!ensureApprovalDepartmentAccessSchema($conn)) {
                        error_log('Approval configuration schema could not be initialized for new user: ' . $conn->error);
                        $message = 'Não foi possível preparar a configuração inicial de aprovações.';
                    } else {
                        $conn->begin_transaction();
                        if ($stmt->execute()) {
                            $newUserId = (int)$conn->insert_id;
                            $defaultConfigurationValid = true;
                            $defaultStages = match ($nivel) {
                                4 => ['supervisor'],
                                5 => ['supervisor', 'administrativo'],
                                6 => [],
                                7 => ['administrativo'],
                                default => [],
                            };
                            $defaultDepartmentIds = $nivel === 4 && $departamento_id !== null
                                ? [(int)$departamento_id]
                                : [];
                            if ($nivel === 5) {
                                $departmentResult = $conn->query('SELECT id FROM departamentos');
                                if (!$departmentResult) {
                                    error_log('Could not load default approval departments for new administrator: ' . $conn->error);
                                    $defaultConfigurationValid = false;
                                } else {
                                    while ($department = $departmentResult->fetch_assoc()) {
                                        $defaultDepartmentIds[] = (int)$department['id'];
                                    }
                                    $departmentResult->free();
                                }
                            }
                            $configurationSaved = $defaultConfigurationValid && saveApprovalConfigurationWithinTransaction(
                                $conn,
                                $newUserId,
                                $defaultStages,
                                $defaultDepartmentIds
                            );
                            if ($configurationSaved && $conn->commit()) {
                                $message = 'Usuário criado com sucesso.';
                            } else {
                                $conn->rollback();
                                error_log('Could not save initial approval configuration for new user ' . $newUserId . ': ' . $conn->error);
                                $message = 'Não foi possível salvar a configuração inicial. O usuário não foi criado.';
                            }
                        } else {
                            $conn->rollback();
                            $message = 'Erro ao criar usuário: ' . $conn->error;
                        }
                    }
                    $stmt->close();
                }
            }
        } elseif ($action === 'set_admin') {
            $user_id = intval($_POST['user_id']);
            $permissions = loadEffectiveUserPermissions($conn, $user_id);
            if ($permissions === null) {
                $message = 'Não foi possível carregar as permissões atuais do usuário.';
            } else {
                $permissions_json = json_encode($permissions, JSON_UNESCAPED_UNICODE);
                $stmt = $conn->prepare("UPDATE usuarios SET nivel = 5, permissions = ? WHERE id = ?");
                $stmt->bind_param('si', $permissions_json, $user_id);
                if ($stmt->execute()) {
                    $message = 'Nível atualizado. Permissões e escopos de aprovação foram mantidos.';
                } else {
                    $message = 'Erro ao atualizar usuário.';
                }
                $stmt->close();
            }
        } elseif ($action === 'set_supervisor') {
            $user_id = intval($_POST['user_id']);
            $permissions = loadEffectiveUserPermissions($conn, $user_id);
            if ($permissions === null) {
                $message = 'Não foi possível carregar as permissões atuais do usuário.';
            } else {
                $permissions_json = json_encode($permissions, JSON_UNESCAPED_UNICODE);
                $stmt = $conn->prepare("UPDATE usuarios SET nivel = 4, permissions = ? WHERE id = ?");
                $stmt->bind_param('si', $permissions_json, $user_id);
                if ($stmt->execute()) {
                    $message = 'Nível atualizado. Permissões e escopos de aprovação foram mantidos.';
                } else {
                    $message = 'Erro ao atualizar usuário.';
                }
                $stmt->close();
            }
        } elseif ($action === 'make_specific_admins') {
        // Marcar logins específicos como administradores do sistema
        $logins = ['admin'];
        $placeholders = implode(',', array_fill(0, count($logins), '?'));
        $types = str_repeat('s', count($logins));
        $stmt = $conn->prepare("UPDATE usuarios SET nivel = 5 WHERE login IN ($placeholders)");
        $stmt->bind_param($types, ...$logins);
        if ($stmt->execute()) {
            $message = 'Os usuários especificados foram atualizados para Administradores (se existirem).';
        } else {
            $message = 'Erro ao atualizar usuários: ' . $conn->error;
        }
        $stmt->close();
    } elseif ($action === 'update') {
        $user_id = intval($_POST['user_id']);
        $nivel = intval($_POST['nivel']);
        $matricula = trim($_POST['matricula'] ?? '');
        $departamento_id = isset($_POST['departamento_id']) && $_POST['departamento_id'] !== '' ? intval($_POST['departamento_id']) : null;
        $ativo = isset($_POST['ativo']) ? 1 : 0;
        $funcionario = isset($_POST['funcionario']) ? 1 : 0;
        $is_admin = isset($_POST['is_admin']) ? 1 : 0;
        if ($is_admin) {
            $nivel = 5;
        }

        $email = trim($_POST['email'] ?? '');
        if ($email === '') {
            $message = 'O e-mail é obrigatório.';
        } else {
            $conn->begin_transaction();
            try {
                $previousStmt = $conn->prepare(
                    'SELECT u.id, u.login, u.nome, u.ativo, u.permissions, u.nivel, u.setor, u.cargo,
                            d.nome AS departamento_nome
                     FROM usuarios u
                     LEFT JOIN departamentos d ON d.id = u.departamento_id
                     WHERE u.id = ?
                     FOR UPDATE'
                );
                if (!$previousStmt) {
                    throw new RuntimeException('Falha ao carregar status anterior.');
                }
                $previousStmt->bind_param('i', $user_id);
                if (!$previousStmt->execute()) {
                    throw new RuntimeException('Falha ao carregar status anterior.');
                }
                $previousUser = $previousStmt->get_result()->fetch_assoc();
                $previousStmt->close();
                if (!$previousUser) {
                    throw new RuntimeException('Usuário não encontrado.');
                }
                $permissions_json = json_encode(
                    resolvePermissionsForUser(
                        $previousUser['permissions'] ?? [],
                        (int)$previousUser['nivel'],
                        (string)($previousUser['setor'] ?? ''),
                        (string)($previousUser['cargo'] ?? ''),
                        (string)($previousUser['departamento_nome'] ?? '')
                    ),
                    JSON_UNESCAPED_UNICODE
                );

                $stmt = $conn->prepare("UPDATE usuarios SET nivel = ?, departamento_id = ?, ativo = ?, matricula = ?, funcionario = ?, email = ?, permissions = ? WHERE id = ?");
                if (!$stmt) {
                    throw new RuntimeException('Falha ao preparar atualização do usuário.');
                }
                $stmt->bind_param('iiisissi', $nivel, $departamento_id, $ativo, $matricula, $funcionario, $email, $permissions_json, $user_id);
                if (!$stmt->execute()) {
                    $stmt->close();
                    throw new RuntimeException('Falha ao atualizar usuário.');
                }
                $stmt->close();

                if (!$statusHistoryReady || !recordUserStatusChange($conn, $previousUser, $ativo, $current_user_id, $current_user_name, '')) {
                    throw new RuntimeException('Falha ao registrar histórico de status.');
                }

                $conn->commit();
                $message = 'Usuário atualizado. Permissões e escopos de aprovação foram mantidos.';
            } catch (Throwable $exception) {
                $conn->rollback();
                $message = 'Erro ao atualizar usuário. Nenhuma alteração foi aplicada.';
            }
        }
    } elseif ($action === 'save_permissions') {
        $user_id = intval($_POST['user_id'] ?? 0);
        $stmt = $conn->prepare("SELECT u.nivel, u.setor, u.cargo, d.nome AS departamento_nome FROM usuarios u LEFT JOIN departamentos d ON d.id = u.departamento_id WHERE u.id = ?");
        $stmt->bind_param('i', $user_id);
        $stmt->execute();
        $existingUser = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($user_id <= 0 || !$existingUser || !$systemAccessReady) {
            $message = 'Não foi possível carregar o usuário ou a configuração dos sistemas.';
        } else {
            $permissions = resolvePermissionsForUser(
                $_POST['permissions'] ?? [],
                (int)$existingUser['nivel'],
                (string)($existingUser['setor'] ?? ''),
                (string)($existingUser['cargo'] ?? ''),
                (string)($existingUser['departamento_nome'] ?? '')
            );
            $permissions_json = json_encode($permissions, JSON_UNESCAPED_UNICODE);
            $systemAccess = is_array($_POST['system_access'] ?? null) ? $_POST['system_access'] : [];

            $conn->begin_transaction();
            try {
                $stmt = $conn->prepare("UPDATE usuarios SET permissions = ? WHERE id = ?");
                if (!$stmt) {
                    throw new RuntimeException('Falha ao preparar permissões funcionais.');
                }
                $stmt->bind_param('si', $permissions_json, $user_id);
                if (!$stmt->execute()) {
                    throw new RuntimeException('Falha ao salvar permissões funcionais.');
                }
                $stmt->close();

                if (!saveUserSystemAccess($conn, $user_id, $systemAccess)) {
                    throw new RuntimeException('Falha ao salvar acessos aos sistemas.');
                }

                $conn->commit();
                $message = 'Permissões atualizadas.';
            } catch (Throwable $exception) {
                $conn->rollback();
                $message = 'Erro ao salvar permissões. Nenhuma alteração foi aplicada.';
            }
        }
    } elseif ($action === 'save_approval_departments') {
        $user_id = (int)($_POST['user_id'] ?? 0);
        $managerStmt = $conn->prepare('SELECT nivel FROM usuarios WHERE id = ? AND ativo = 1 LIMIT 1');
        if (!$managerStmt) {
            error_log('Could not prepare approval assignment manager validation: ' . $conn->error);
            $message = 'Não foi possível validar o administrador.';
            $managerUser = [];
        } else {
            $managerStmt->bind_param('i', $current_user_id);
            if (!$managerStmt->execute()) {
                error_log('Could not validate approval assignment manager: ' . $managerStmt->error);
                $message = 'Não foi possível validar o administrador.';
                $managerUser = [];
            } else {
                $managerUser = $managerStmt->get_result()->fetch_assoc() ?: [];
            }
            $managerStmt->close();
        }

        if ($message === '' && !canManageApprovalDepartmentAssignments($managerUser)) {
            $message = 'Somente administradores podem alterar departamentos de aprovação.';
        } elseif ($message === '' && $user_id <= 0) {
            $message = 'Usuário inválido.';
        } elseif ($message === '' && !ensureApprovalDepartmentAccessSchema($conn)) {
            error_log('Approval department schema is unavailable for user ' . $user_id . ': ' . $conn->error);
            $message = 'Não foi possível carregar a configuração de departamentos de aprovação.';
        } elseif ($message === '') {
            $targetStmt = $conn->prepare(
                'SELECT u.id, u.nivel, u.cargo, u.setor, u.permissions, u.departamento_id,
                        d.nome AS departamento_nome
                 FROM usuarios u
                 LEFT JOIN departamentos d ON d.id = u.departamento_id
                 WHERE u.id = ?
                 LIMIT 1'
            );
            if (!$targetStmt) {
                error_log('Could not prepare approval assignment target lookup: ' . $conn->error);
                $message = 'Não foi possível validar o usuário selecionado.';
            } else {
                $targetStmt->bind_param('i', $user_id);
                if (!$targetStmt->execute()) {
                    error_log('Could not load approval assignment target: ' . $targetStmt->error);
                    $message = 'Não foi possível validar o usuário selecionado.';
                    $targetUser = null;
                } else {
                    $targetUser = $targetStmt->get_result()->fetch_assoc();
                }
                $targetStmt->close();

                if ($message === '' && (!$targetUser || !isApprovalDepartmentAssignmentTarget($targetUser))) {
                    $message = 'A configuração de aprovações está disponível para usuários habilitados ou elegíveis como aprovadores.';
                }

                if ($message === '') {
                    $departmentResult = $conn->query('SELECT id FROM departamentos');
                    if (!$departmentResult) {
                        error_log('Could not validate approval departments: ' . $conn->error);
                        $message = 'Não foi possível validar os departamentos selecionados.';
                    } else {
                        $validDepartmentIds = [];
                        while ($department = $departmentResult->fetch_assoc()) {
                            $validDepartmentIds[(int)$department['id']] = true;
                        }
                        $departmentResult->free();
                        $submittedDepartmentIds = $_POST['departments'] ?? [];
                        $selectedDepartmentIds = [];
                        $invalidSelection = !is_array($submittedDepartmentIds);
                        if (is_array($submittedDepartmentIds)) {
                            foreach ($submittedDepartmentIds as $departmentId) {
                                if (!is_scalar($departmentId) || !ctype_digit((string)$departmentId)) {
                                    $invalidSelection = true;
                                    continue;
                                }
                                $selectedDepartmentIds[] = (int)$departmentId;
                            }
                        }
                        $selectedDepartmentIds = array_values(array_unique($selectedDepartmentIds));
                        $invalidSelection = $invalidSelection || count(array_filter(
                            $selectedDepartmentIds,
                            static fn(int $id): bool => $id <= 0 || !isset($validDepartmentIds[$id])
                        )) > 0;
                        $submittedStages = $_POST['approval_stages'] ?? [];
                        $selectedStages = [];
                        $validStages = ['supervisor', 'administrativo'];
                        $invalidSelection = $invalidSelection || !is_array($submittedStages);
                        if (is_array($submittedStages)) {
                            foreach ($submittedStages as $stage) {
                                if (!is_string($stage) || !in_array($stage, $validStages, true)) {
                                    $invalidSelection = true;
                                    continue;
                                }
                                $selectedStages[] = $stage;
                            }
                        }

                        if ($invalidSelection) {
                            $message = 'Uma ou mais etapas ou departamentos selecionados são inválidos.';
                        } elseif (!saveApprovalConfigurationAcrossDatabases($conn, $user_id, $selectedStages, $selectedDepartmentIds)) {
                            error_log('Could not save approval configuration for user ' . $user_id . ': ' . $conn->error);
                            $message = 'Não foi possível salvar as etapas e departamentos de aprovação.';
                        } else {
                            $message = 'Etapas e departamentos de aprovação atualizados.';
                        }
                    }
                }
            }
        }
    } elseif ($action === 'delete') {
        $user_id = intval($_POST['user_id'] ?? 0);
        if ($user_id <= 0) {
            $message = 'Usuário inválido.';
        } elseif ($user_id === $current_user_id) {
            $message = 'Você não pode remover a sua própria conta.';
        } else {
            $stmt = $conn->prepare("DELETE FROM usuarios WHERE id = ?");
            $stmt->bind_param('i', $user_id);
            if ($stmt->execute()) {
                $message = 'Usuário removido com sucesso.';
            } else {
                $message = 'Erro ao remover usuário: ' . $conn->error;
            }
            $stmt->close();
        }
    } elseif ($action === 'bulk_status') {
            $selectedUsers = array_values(array_unique(array_filter(array_map('intval', $_POST['selected_users'] ?? []), static function ($id) use ($current_user_id) {
                return $id > 0 && $id !== $current_user_id;
            })));
            $bulkStatus = ($_POST['bulk_status'] ?? '') === 'active' ? 1 : 0;
            if ($selectedUsers === []) {
                $message = 'Selecione pelo menos um usuário.';
            } else {
                $placeholders = implode(',', array_fill(0, count($selectedUsers), '?'));
                $conn->begin_transaction();
                try {
                    $previousStmt = $conn->prepare("SELECT id, login, nome, ativo FROM usuarios WHERE id IN ($placeholders) FOR UPDATE");
                    if (!$previousStmt) {
                        throw new RuntimeException('Falha ao carregar status anteriores.');
                    }
                    $previousTypes = str_repeat('i', count($selectedUsers));
                    $previousStmt->bind_param($previousTypes, ...$selectedUsers);
                    if (!$previousStmt->execute()) {
                        throw new RuntimeException('Falha ao carregar status anteriores.');
                    }
                    $previousUsers = $previousStmt->get_result()->fetch_all(MYSQLI_ASSOC);
                    $previousStmt->close();

                    $types = str_repeat('i', count($selectedUsers) + 1);
                    $params = array_merge([$bulkStatus], $selectedUsers);
                    $stmt = $conn->prepare("UPDATE usuarios SET ativo = ? WHERE id IN ($placeholders)");
                    if (!$stmt) {
                        throw new RuntimeException('Falha ao preparar atualização em lote.');
                    }
                    $stmt->bind_param($types, ...$params);
                    if (!$stmt->execute()) {
                        $stmt->close();
                        throw new RuntimeException('Falha ao atualizar status em lote.');
                    }
                    $stmt->close();

                    foreach ($previousUsers as $previousUser) {
                        if (!$statusHistoryReady || !recordUserStatusChange($conn, $previousUser, $bulkStatus, $current_user_id, $current_user_name, '')) {
                            throw new RuntimeException('Falha ao registrar histórico de status.');
                        }
                    }

                    $conn->commit();
                    $message = 'Status dos usuários atualizado e histórico registrado.';
                } catch (Throwable $exception) {
                    $conn->rollback();
                    $message = 'Erro ao atualizar status. Nenhuma alteração foi aplicada.';
                }
            }
        }
    }
}

// Buscar departamentos
$departamentos = [];
$res = $conn->query("SELECT id, nome FROM departamentos ORDER BY nome");
if ($res) {
    while ($d = $res->fetch_assoc()) {
        $departamentos[] = $d;
    }
}

// Buscar totais globais para o resumo e paginar a listagem sem sobrecarregar a tela
$usuarios = [];
$hasCargoColumn = false;
$cargoCheck = $conn->query("SHOW COLUMNS FROM usuarios LIKE 'cargo'");
if ($cargoCheck && $cargoCheck->num_rows > 0) {
    $hasCargoColumn = true;
}

$searchTerm = trim((string)($_GET['search'] ?? ''));
$departmentFilter = trim((string)($_GET['department'] ?? ''));
$statusFilter = trim((string)($_GET['status'] ?? ''));
$levelFilter = trim((string)($_GET['level'] ?? ''));

$summaryCounts = [
    'total' => 0,
    'ativos' => 0,
    'inativos' => 0,
    'usuarios' => 0,
    'funcionarios' => 0,
    'lideres' => 0,
    'supervisores' => 0,
    'admins' => 0,
    'administrativos' => 0,
];
$countResult = $conn->query("SELECT COUNT(*) AS total, SUM(ativo = 1) AS ativos, SUM(ativo = 0) AS inativos, SUM(nivel = 1) AS usuarios, SUM(nivel = 2) AS funcionarios, SUM(nivel = 3) AS lideres, SUM(nivel = 4) AS supervisores, SUM(nivel = 5) AS admins, SUM(nivel = 7) AS administrativos FROM usuarios");
if ($countResult && $countResult->num_rows > 0) {
    $countRow = $countResult->fetch_assoc();
    $summaryCounts['total'] = (int)($countRow['total'] ?? 0);
    $summaryCounts['ativos'] = (int)($countRow['ativos'] ?? 0);
    $summaryCounts['inativos'] = (int)($countRow['inativos'] ?? 0);
    $summaryCounts['usuarios'] = (int)($countRow['usuarios'] ?? 0);
    $summaryCounts['funcionarios'] = (int)($countRow['funcionarios'] ?? 0);
    $summaryCounts['lideres'] = (int)($countRow['lideres'] ?? 0);
    $summaryCounts['supervisores'] = (int)($countRow['supervisores'] ?? 0);
    $summaryCounts['admins'] = (int)($countRow['admins'] ?? 0);
    $summaryCounts['administrativos'] = (int)($countRow['administrativos'] ?? 0);
}

$filterWhere = [];
$filterParams = [];
$filterTypes = '';

if ($searchTerm !== '') {
    $searchPattern = '%' . $searchTerm . '%';
    $searchFields = [
        'LOWER(u.nome) LIKE LOWER(?)',
        'LOWER(u.login) LIKE LOWER(?)',
        'LOWER(u.email) LIKE LOWER(?)',
        'LOWER(u.matricula) LIKE LOWER(?)',
    ];
    if ($hasCpfColumn) {
        $searchFields[] = 'u.cpf LIKE ?';
    }
    $filterWhere[] = '(' . implode(' OR ', $searchFields) . ')';
    $filterParams[] = $searchPattern;
    $filterParams[] = $searchPattern;
    $filterParams[] = $searchPattern;
    $filterParams[] = $searchPattern;
    if ($hasCpfColumn) {
        $filterParams[] = $searchPattern;
    }
    $filterTypes .= str_repeat('s', count($searchFields));
}

if ($departmentFilter !== '') {
    if ($departmentFilter === '__sem_departamento__') {
        $filterWhere[] = 'u.departamento_id IS NULL';
    } else {
        $departmentPattern = '%' . $departmentFilter . '%';
        $filterWhere[] = 'LOWER(d.nome) LIKE LOWER(?)';
        $filterParams[] = $departmentPattern;
        $filterTypes .= 's';
    }
}

if ($statusFilter !== '') {
    $filterWhere[] = 'u.ativo = ?';
    $filterParams[] = ($statusFilter === 'active') ? 1 : 0;
    $filterTypes .= 'i';
}

if ($levelFilter !== '' && ctype_digit($levelFilter)) {
    $filterWhere[] = 'u.nivel = ?';
    $filterParams[] = (int)$levelFilter;
    $filterTypes .= 'i';
}

$countSql = "SELECT COUNT(*) AS total FROM usuarios u LEFT JOIN departamentos d ON u.departamento_id = d.id";
if (!empty($filterWhere)) {
    $countSql .= ' WHERE ' . implode(' AND ', $filterWhere);
}

$countStmt = $conn->prepare($countSql);
if ($countStmt) {
    if ($filterParams !== []) {
        $countStmt->bind_param($filterTypes, ...$filterParams);
    }
    $countStmt->execute();
    $countRes = $countStmt->get_result();
    if ($countRes && $countRes->num_rows > 0) {
        $countRow = $countRes->fetch_assoc();
        $totalUsuarios = (int)($countRow['total'] ?? 0);
    } else {
        $totalUsuarios = 0;
    }
    $countStmt->close();
} else {
    $totalUsuarios = $summaryCounts['total'];
}

$page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$pageSize = 50;
$totalPages = max(1, (int)ceil($totalUsuarios / $pageSize));
if ($page > $totalPages) {
    $page = $totalPages;
}
$userListParams = array_filter([
    'search' => $searchTerm,
    'department' => $departmentFilter,
    'status' => $statusFilter,
    'level' => $levelFilter,
    'page' => $page,
], static fn($value): bool => $value !== '');
$userListQuery = http_build_query($userListParams);
$offset = ($page - 1) * $pageSize;

$sqlUsuarios = "SELECT u.id, u.login, u.nome, u.email, u.matricula, u.nivel, u.ativo, u.departamento_id, u.permissions, u.funcionario, d.nome AS departamento_nome";
if ($hasCpfColumn) {
    $sqlUsuarios .= ", u.cpf";
}
if ($hasCargoColumn) {
    $sqlUsuarios .= ", u.cargo";
}
if ($hasEmploymentTypeColumn) {
    $sqlUsuarios .= ", u.vinculo_empregaticio";
}
if ($employeeSourceTablesReady) {
    $sqlUsuarios .= ", (SELECT GROUP_CONCAT(CONCAT(fc.nome, ' (', fc.id, ')') ORDER BY fc.id SEPARATOR ', ')
        FROM usuarios_fontes_cadastro ufc
        INNER JOIN fontes_cadastro fc ON fc.id = ufc.fonte_id
        WHERE ufc.usuario_id = u.id) AS fontes_cadastro,
        (SELECT ufc.endereco
         FROM usuarios_fontes_cadastro ufc
         WHERE ufc.usuario_id = u.id AND ufc.fonte_id = " . EMPLOYEE_SOURCE_SECONDARY . "
         LIMIT 1) AS endereco";
}
$sqlUsuarios .= " FROM usuarios u LEFT JOIN departamentos d ON u.departamento_id = d.id";
if (!empty($filterWhere)) {
    $sqlUsuarios .= ' WHERE ' . implode(' AND ', $filterWhere);
}
$sqlUsuarios .= " ORDER BY u.nome LIMIT ? OFFSET ?";

$stmtUsuarios = $conn->prepare($sqlUsuarios);
if ($stmtUsuarios) {
    $bindParams = $filterParams;
    $bindParams[] = $pageSize;
    $bindParams[] = $offset;
    $bindTypes = $filterTypes . 'ii';
    if ($bindParams !== []) {
        $stmtUsuarios->bind_param($bindTypes, ...$bindParams);
    }
    $stmtUsuarios->execute();
    $res = $stmtUsuarios->get_result();
    if ($res) {
        while ($u = $res->fetch_assoc()) {
            $u['effective_permissions'] = normalizeUserPermissions($u['permissions'] ?? []);
            $u['permissions'] = $u['permissions'] ?? '';
            $usuarios[] = $u;
        }
    }
    $stmtUsuarios->close();
}

$usuarios_ativos = $summaryCounts['ativos'];
$usuarios_inativos = $summaryCounts['inativos'];
$usuarios_usuarios = $summaryCounts['usuarios'];
$usuarios_funcionarios = $summaryCounts['funcionarios'];
$usuarios_lideres = $summaryCounts['lideres'];
$usuarios_supervisores = $summaryCounts['supervisores'];
$usuarios_admins = $summaryCounts['admins'];

$departmentSummary = [];
$departmentSummaryResult = $conn->query("SELECT COALESCE(d.nome, 'Sem departamento') AS nome, COUNT(*) AS total FROM usuarios u LEFT JOIN departamentos d ON u.departamento_id = d.id GROUP BY d.id, d.nome ORDER BY total DESC, nome ASC LIMIT 5");
if ($departmentSummaryResult) {
    while ($departmentRow = $departmentSummaryResult->fetch_assoc()) {
        $departmentSummary[] = [
            'nome' => $departmentRow['nome'] ?? 'Sem departamento',
            'total' => (int)($departmentRow['total'] ?? 0),
        ];
    }
}

$validationPending = [];
$secondaryDuplicatePendingExclusionSql = '
      AND NOT (
          vp.rh_fonte_id = ' . EMPLOYEE_SOURCE_SECONDARY . '
          AND (
              EXISTS (
                  SELECT 1
                  FROM usuarios_validacao_pendencias principal_pending
                  WHERE principal_pending.rh_fonte_id = ' . EMPLOYEE_SOURCE_PRIMARY . '
                    AND principal_pending.rh_cpf = vp.rh_cpf
                    AND principal_pending.status_validacao IN (\'PENDENTE\',\'REVISAR\',\'APROVADO\')
              )
              OR EXISTS (
                  SELECT 1
                  FROM usuarios_fontes_cadastro principal_link
                  WHERE principal_link.fonte_id = ' . EMPLOYEE_SOURCE_PRIMARY . '
                    AND principal_link.cpf = vp.rh_cpf
              )
          )
      )';
$validationResult = $validationTablesReady ? $conn->query("SELECT vp.*, COALESCE(u.nome, vp.rh_nome) AS nome,
    COALESCE(u.matricula, vp.rh_matricula) AS matricula,
    COALESCE(u.cargo, vp.cargo_sugerido) AS usuario_cargo,
    COALESCE(u.setor, vp.rh_setor, '') AS setor,
    COALESCE(NULLIF(vp.rh_cpf, ''), NULLIF(u.cpf, ''), '') AS cpf_exibicao,
    {$originExpression} AS centro_custo_nome,
    {$workplaceExpression} AS estabelecimento_nome,
    d.nome AS departamento_atual_nome
    FROM usuarios_validacao_pendencias vp
    LEFT JOIN usuarios u ON u.id = vp.usuario_id
    LEFT JOIN departamentos d ON d.id = vp.departamento_atual_id
    WHERE vp.status_validacao IN ('PENDENTE','REVISAR')
      {$secondaryDuplicatePendingExclusionSql}
    ORDER BY vp.data_deteccao DESC, nome") : false;
if ($validationResult) {
    while ($row = $validationResult->fetch_assoc()) {
        $originParts = array_filter([
            trim((string)($row['centro_custo_nome'] ?? '')),
            trim((string)($row['setor'] ?? '')),
            trim((string)($row['estabelecimento_nome'] ?? '')),
        ]);
        $liveOrigin = implode(' | ', array_unique($originParts));
        $liveSuggestion = suggestDepartmentForUser($liveOrigin, $row['usuario_cargo'] ?? $row['cargo_sugerido'] ?? '');
        if ($liveOrigin !== '' && !empty($row['usuario_id'])) {
            $row['origem'] = str_starts_with((string)$row['origem'], 'Complementar | ')
                ? 'Complementar | ' . $liveOrigin
                : $liveOrigin;
        }
        if ($liveSuggestion['department'] !== 'REVISAR') {
            $row['departamento_sugerido'] = $liveSuggestion['department'];
            $row['regra_classificacao'] = $liveSuggestion['rule'];
            $row['status_validacao'] = 'PENDENTE';
        }
        $validationPending[] = $row;
    }
}
$validationCount = count($validationPending);
$validationCorrectionCount = 0;
$validationReviewCount = 0;
$validationApprovedToday = 0;
foreach ($validationPending as $pending) {
    $validationCorrectionCount += $pending['tipo_pendencia'] === 'CORRECAO' ? 1 : 0;
    $validationReviewCount += $pending['status_validacao'] === 'REVISAR' ? 1 : 0;
}
$validationApprovedResult = $validationTablesReady
    ? $conn->query("SELECT COUNT(*) AS total FROM usuarios_validacao_pendencias WHERE status_validacao='APROVADO' AND DATE(data_validacao)=CURDATE()")
    : false;
if ($validationApprovedResult) {
    $validationApprovedToday = (int)($validationApprovedResult->fetch_assoc()['total'] ?? 0);
}

$offboardingPending = [];
$offboardingPendingResult = $validationTablesReady && !$employeeSourceReferenceMode
    ? $conn->query("SELECT p.id, p.usuario_id, p.primary_file, p.secondary_file,
            p.primary_modified, p.secondary_modified, p.motivo, p.ultima_varredura,
            u.nome, u.login, u.matricula, u.cpf
        FROM usuarios_desligamento_pendencias p
        JOIN usuarios u ON u.id = p.usuario_id
        WHERE p.status='PENDENTE'
        ORDER BY p.ultima_varredura DESC, u.nome ASC")
    : false;
if ($offboardingPendingResult) {
    while ($row = $offboardingPendingResult->fetch_assoc()) {
        $offboardingPending[] = $row;
    }
    $offboardingPendingResult->free();
} elseif ($validationTablesReady && !$employeeSourceReferenceMode) {
    error_log('Could not load pending employee offboarding reviews: ' . $conn->error);
    if ($message === '') {
        $message = 'Não foi possível carregar a fila de revisão de desligamentos.';
    }
}

$conn->close();
?>

<!DOCTYPE html>
<html lang="pt-BR">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin - Gerenciar Usuários</title>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', 'Helvetica Neue', sans-serif;
            background: linear-gradient(135deg, #f5f7fa 0%, #f0f2f5 100%);
            color: #1a1a1a;
            min-height: 100vh;
        }

        .navbar {
            background: linear-gradient(135deg, #014DA1 0%, #0a5ecf 100%);
            color: white;
            padding: 16px 32px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            box-shadow: 0 8px 32px rgba(1, 77, 161, 0.2);
            position: sticky;
            top: 0;
            z-index: 100;
        }

        .navbar-brand {
            font-size: 22px;
            font-weight: 700;
            letter-spacing: -0.5px;
        }

        .navbar-menu {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .btn-voltar {
            background: rgba(255, 255, 255, 0.15);
            color: white;
            padding: 10px 18px;
            border-radius: 8px;
            text-decoration: none;
            font-size: 14px;
            font-weight: 500;
            transition: all 0.3s ease;
            border: 1px solid rgba(255, 255, 255, 0.2);
        }

        .btn-voltar:hover {
            background: rgba(255, 255, 255, 0.25);
            border-color: rgba(255, 255, 255, 0.3);
            transform: translateY(-2px);
        }

        .btn-logout {
            background: rgba(255, 255, 255, 0.25);
            color: white;
            padding: 10px 18px;
            border-radius: 8px;
            text-decoration: none;
            font-size: 14px;
            font-weight: 600;
            transition: all 0.3s ease;
            border: 1px solid rgba(255, 255, 255, 0.2);
        }

        .btn-logout:hover {
            background: #e53935;
            border-color: #e53935;
            transform: translateY(-2px);
        }

        .container {
            max-width: 1400px;
            margin: 0 auto;
            padding: 32px 16px;
        }

        h1 {
            font-size: 32px;
            font-weight: 700;
            margin-bottom: 8px;
            color: #1a1a1a;
            letter-spacing: -0.5px;
        }

        h3 {
            font-size: 18px;
            font-weight: 700;
            margin-bottom: 16px;
            color: #1a1a1a;
        }

        h4 {
            font-size: 14px;
            font-weight: 700;
            margin-bottom: 12px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: #666;
        }

        .grid-vertical {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 24px;
            margin-top: 24px;
        }

        @media (max-width: 1024px) {
            .grid-vertical {
                grid-template-columns: 1fr;
            }
        }

        .col {
            display: flex;
            flex-direction: column;
        }

        .card {
            background: white;
            border-radius: 16px;
            padding: 24px;
            box-shadow: 0 8px 24px rgba(0, 0, 0, 0.08);
            transition: all 0.3s ease;
            border: 1px solid #eef2f7;
        }

        .card:hover {
            box-shadow: 0 12px 32px rgba(0, 0, 0, 0.12);
        }

        .page-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 16px;
            margin-bottom: 20px;
            flex-wrap: wrap;
        }

        .page-subtitle {
            color: #667085;
            margin-top: 6px;
            font-size: 15px;
        }

        .page-actions {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
        }

        .summary-toolbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            margin-bottom: 12px;
            flex-wrap: wrap;
        }

        .summary-title {
            font-size: 14px;
            font-weight: 700;
            color: #344054;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .summary-stats {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
            gap: 12px;
            margin-bottom: 20px;
        }

        .stat-item {
            background: linear-gradient(135deg, #f8fbff 0%, #f2f6ff 100%);
            border: 1px solid #e6eefb;
            border-radius: 12px;
            padding: 16px;
        }

        .stat-label {
            color: #667085;
            font-size: 12px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            font-weight: 700;
            margin-bottom: 6px;
        }

        .stat-value {
            font-size: 24px;
            font-weight: 700;
            color: #014DA1;
        }

        .section-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            margin-bottom: 16px;
        }

        .permission-legend {
            background: #f8fbff;
            border: 1px solid #e6eefb;
            border-radius: 12px;
            padding: 14px 16px;
            margin-bottom: 20px;
        }

        .permission-legend-title {
            font-size: 13px;
            font-weight: 700;
            color: #014DA1;
            margin-bottom: 8px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .permission-legend-list {
            display: grid;
            gap: 6px;
            color: #475467;
            font-size: 13px;
        }

        .muted {
            color: #667085;
            font-size: 13px;
            margin-top: 4px;
        }

        .table-wrapper {
            overflow-x: auto;
            border: 1px solid #e8ecf3;
            border-radius: 12px;
        }

        .table-actions {
            display: flex;
            flex-direction: column;
            gap: 8px;
            align-items: flex-start;
        }

        .users-toolbar {
            display: flex;
            flex-wrap: wrap;
            gap: 12px;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 16px;
        }

        .users-toolbar .search-field {
            flex: 1 1 280px;
        }

        .users-toolbar .search-field input {
            margin-bottom: 0;
            padding-left: 42px;
        }

        .users-toolbar .filter-group {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
        }

        .users-toolbar .filter-group select {
            min-width: 150px;
            margin-bottom: 0;
        }

        .results-count {
            color: #667085;
            font-size: 13px;
            font-weight: 600;
            margin-left: auto;
        }

        .users-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(290px, 1fr));
            gap: 14px;
            }

            .users-table {
                width: 100%;
                border-collapse: collapse;
                min-width: 820px;
            }

            .users-table th,
            .users-table td {
                padding: 13px 14px;
                border-bottom: 1px solid #e8ecf3;
                text-align: left;
                vertical-align: middle;
            }

            .users-table th {
                background: #f8fafc;
                color: #667085;
                font-size: 11px;
                letter-spacing: .05em;
                text-transform: uppercase;
                white-space: nowrap;
            }

            .users-table tbody tr:hover {
                background: #f8fbff;
            }

            .user-cell {
                display: flex;
                align-items: center;
                gap: 10px;
                min-width: 230px;
            }

            .user-cell strong {
                display: block;
                color: #172033;
            }

            .user-cell small,
            .table-secondary {
                display: block;
                color: #667085;
                font-size: 12px;
                margin-top: 3px;
            }

            .bulk-toolbar {
                display: flex;
                align-items: center;
                gap: 10px;
                flex-wrap: wrap;
                margin: 0 0 12px;
                padding: 10px 12px;
                border: 1px solid #dbe5f0;
                border-radius: 10px;
                background: #f8fbff;
            }

            .bulk-toolbar[hidden] { display: none; }

            .bulk-toolbar strong { color: #174a86; font-size: 13px; }

            .bulk-toolbar button {
                border: 1px solid #b9c9dc;
                border-radius: 7px;
                background: #fff;
                color: #174a86;
                padding: 7px 10px;
                cursor: pointer;
                font-weight: 700;
            }

            .table-actions-inline {
                display: flex;
                flex-wrap: wrap;
                gap: 6px;
                align-items: center;
            }

            @media (max-width: 760px) {
                .filter-row { grid-template-columns: repeat(2, minmax(0, 1fr)); }
                .filter-row .filter-field:nth-child(1),
                .filter-row .filter-field:nth-child(2) { grid-column: 1 / -1; }
            }
        .pagination {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 8px;
            margin-top: 18px;
        }

        .pagination a {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 40px;
            padding: 8px 10px;
            border-radius: 10px;
            border: 1px solid #d0d7e2;
            background: #ffffff;
            color: #334155;
            text-decoration: none;
            font-size: 13px;
            font-weight: 700;
        }

        .pagination a.active {
            background: #014DA1;
            border-color: #014DA1;
            color: #ffffff;
        }

        .pagination a:hover {
            border-color: #014DA1;
            color: #014DA1;
            text-decoration: none;
        }

        .user-card {
            border: 1px solid #e7ebf2;
            border-radius: 14px;
            padding: 16px;
            background: linear-gradient(135deg, #fcfdff 0%, #f8fbff 100%);
            display: flex;
            flex-direction: column;
            gap: 12px;
            transition: all 0.2s ease;
        }

        .user-card:hover {
            border-color: #c7dbf7;
            box-shadow: 0 10px 24px rgba(1, 77, 161, 0.1);
            transform: translateY(-2px);
        }

        .user-card-header {
            display: flex;
            align-items: flex-start;
            gap: 10px;
        }

        .user-avatar {
            width: 44px;
            height: 44px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-weight: 700;
            background: linear-gradient(135deg, #014DA1 0%, #0a5ecf 100%);
            flex-shrink: 0;
        }

        .user-title {
            display: flex;
            flex-direction: column;
            gap: 2px;
        }

        .user-name {
            font-weight: 700;
            color: #111827;
            font-size: 15px;
        }

        .user-login {
            color: #667085;
            font-size: 13px;
        }

        .user-meta {
            display: flex;
            flex-direction: column;
            gap: 4px;
            color: #475467;
            font-size: 13px;
        }

        .user-badges {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            align-items: center;
        }

        .badge {
            white-space: nowrap;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 6px 10px;
            border-radius: 999px;
            background: #f3f6fb;
            color: #334155;
            font-size: 12px;
            font-weight: 700;
        }

        .badge-level {
            background: #e8f0ff;
            color: #014DA1;
        }

        .status-pill {
            display: inline-flex;
            align-items: center;
            padding: 4px 8px;
            border-radius: 999px;
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.3px;
        }

        .status-pill.active {
            background: #e7f7ed;
            color: #19733b;
        }

        .status-pill.inactive {
            background: transparent;
            color: #b42318;
            border: 0;
            padding: 0;
            font-size: 18px;
        }

        .user-actions {
            display: flex;
            flex-direction: column;
            gap: 8px;
            margin-top: auto;
        }

        .user-actions .chip {
            width: fit-content;
        }

        .user-actions .action-row {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            align-items: center;
        }

        .user-actions form {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            align-items: center;
        }

        .user-actions select {
            min-width: 120px;
            margin-bottom: 0;
        }

        .user-actions .btn {
            padding: 8px 12px;
            font-size: 13px;
        }

        .empty-state {
            padding: 24px;
            text-align: center;
            color: #667085;
            border: 1px dashed #d0d7e2;
            border-radius: 12px;
            background: #fafbfc;
        }

        @media (max-width: 768px) {
            .users-toolbar {
                flex-direction: column;
                align-items: stretch;
            }

            .results-count {
                margin-left: 0;
            }

            .filter-group {
                width: 100%;
            }

            .filter-group select {
                flex: 1;
            }

            .users-grid {
                grid-template-columns: 1fr;
            }
        }

        .modal-backdrop {
            position: fixed;
            inset: 0;
            background: rgba(15, 23, 42, 0.6);
            display: none;
            align-items: center;
            justify-content: center;
            padding: 24px;
            z-index: 1100;
        }

        .modal-backdrop.active {
            display: flex;
        }

        .modal-panel {
            background: white;
            width: min(900px, 100%);
            border-radius: 16px;
            box-shadow: 0 24px 60px rgba(0, 0, 0, 0.24);
            max-height: 90vh;
            overflow: auto;
        }

        .modal-panel-lg {
            width: min(980px, 100%);
        }
        #validationModal.modal-backdrop { padding: 20px; }
        #validationModal .modal-panel-lg { display: flex; flex-direction: column; width: min(96vw, 1600px); max-height: calc(100dvh - 40px); }
        #validationModal .modal-header { flex: 0 0 auto; position: sticky; top: 0; z-index: 2; background: #fff; }
        #validationModal .modal-body { min-height: 0; overflow: auto; }
        #offboardingModal.modal-backdrop { padding: 20px; }
        #offboardingModal .modal-panel-lg { display: flex; flex-direction: column; width: min(96vw, 1500px); max-height: calc(100dvh - 40px); }
        #offboardingModal .modal-header { flex: 0 0 auto; position: sticky; top: 0; z-index: 2; background: #fff; }
        #offboardingModal .modal-body { min-height: 0; overflow: auto; }
        #offboardingModal table { width: 100%; }
        #offboardingModal td small { display: block; margin-top: 3px; color: #748195; }
        #offboardingModal .offboarding-review-actions { display: flex; flex-wrap: wrap; gap: 6px; min-width: 220px; }
        #offboardingModal .offboarding-review-actions .btn { padding: 7px 10px; font-size: 11px; }
        #offboardingBulkConfirmModal { z-index: 1110; }
        #offboardingBulkConfirmModal .modal-panel { width: min(460px, 100%); }
        .offboarding-confirm-actions { display: flex; justify-content: flex-end; flex-wrap: wrap; gap: 8px; margin-top: 20px; }
        #validationScanResultModal { z-index: 1110; }
        #validationScanResultModal.modal-backdrop { padding: 20px; }
        #validationScanResultModal .modal-panel { display: flex; flex-direction: column; width: min(840px, 100%); max-height: calc(100dvh - 40px); overflow: hidden; }
        #validationScanResultModal .modal-header { flex: 0 0 auto; position: sticky; top: 0; z-index: 2; background: #fff; }
        #validationScanResultModal .modal-body { min-height: 0; overflow-y: auto; }
        .validation-scan-heading { display: flex; align-items: flex-start; gap: 12px; }
        .validation-scan-success-icon { display: grid; flex: 0 0 38px; width: 38px; height: 38px; place-items: center; border: 1px solid #cce8d7; border-radius: 12px; background: #f0faf4; color: #21804b; font-size: 19px; font-weight: 800; }
        .validation-scan-heading h3 { margin: 0; color: #1d2939; font-size: 19px; }
        .validation-scan-heading p { margin: 4px 0 0; color: #667085; font-size: 12px; line-height: 1.5; }
        .validation-scan-section + .validation-scan-section { margin-top: 21px; padding-top: 19px; border-top: 1px solid #edf0f4; }
        .validation-scan-section h4 { margin: 0 0 11px; color: #344054; font-size: 13px; font-weight: 750; }
        .validation-scan-metrics { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 9px; }
        .validation-scan-metric { display: grid; align-content: start; min-width: 0; min-height: 92px; gap: 5px; padding: 12px; border: 1px solid #e6eaf0; border-radius: 10px; background: #fafbfc; animation: validation-scan-card-in 240ms ease-out both; transition: transform 160ms ease, box-shadow 160ms ease; }
        .validation-scan-metric:hover { transform: translateY(-2px); box-shadow: 0 5px 14px rgba(16, 24, 40, 0.07); }
        .validation-scan-metric:nth-child(2) { animation-delay: 35ms; }
        .validation-scan-metric:nth-child(3) { animation-delay: 70ms; }
        .validation-scan-metric:nth-child(4) { animation-delay: 105ms; }
        @keyframes validation-scan-card-in { from { opacity: 0; transform: translateY(5px); } to { opacity: 1; transform: translateY(0); } }
        .validation-scan-metric[data-tone="green"] { border-color: #d7ecdf; background: #f5fbf7; }
        .validation-scan-metric[data-tone="blue"] { border-color: #d9e7fa; background: #f5f9ff; }
        .validation-scan-metric[data-tone="amber"] { border-color: #f1e2bd; background: #fffbf2; }
        .validation-scan-metric[data-tone="red"] { border-color: #f2d5d2; background: #fff8f7; }
        .validation-scan-metric-value { color: #253448; font-size: 23px; font-weight: 800; line-height: 1.15; font-variant-numeric: tabular-nums; }
        .validation-scan-metric[data-tone="green"] .validation-scan-metric-value { color: #26734a; }
        .validation-scan-metric[data-tone="blue"] .validation-scan-metric-value { color: #245c9e; }
        .validation-scan-metric[data-tone="amber"] .validation-scan-metric-value { color: #8a6413; }
        .validation-scan-metric-label { color: #667085; font-size: 11px; line-height: 1.4; overflow-wrap: anywhere; }
        .validation-scan-source { padding: 13px; border: 1px solid #e6eaf0; border-radius: 11px; background: #fff; }
        .validation-scan-source + .validation-scan-source { margin-top: 9px; }
        .validation-scan-source-header { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 10px; }
        .validation-scan-source-header strong { color: #253448; font-size: 13px; }
        .validation-scan-source-header span { color: #748195; font-size: 11px; overflow-wrap: anywhere; text-align: right; }
        .validation-scan-source .validation-scan-metrics { grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px; }
        .validation-scan-source .validation-scan-metric { min-height: 76px; padding: 10px; }
        .validation-scan-source .validation-scan-metric-value { font-size: 19px; }
        .validation-scan-final { display: flex; align-items: flex-start; gap: 10px; padding: 12px 13px; border: 1px solid #dcebe1; border-radius: 10px; background: #f7fbf8; color: #3e5b48; font-size: 12px; line-height: 1.55; }
        .validation-scan-final strong { display: block; margin-bottom: 2px; color: #286440; }
        .validation-scan-final p { margin: 0; }
        .validation-scan-final-icon { color: #25804a; font-weight: 800; }
        .validation-scan-result-actions { display: flex; justify-content: flex-end; margin-top: 16px; }
        @media (max-width: 700px) {
            #validationScanResultModal.modal-backdrop { padding: 10px; }
            #validationScanResultModal .modal-panel { max-height: calc(100dvh - 20px); }
            #validationScanResultModal .modal-header { padding: 15px 16px; }
            #validationScanResultModal .modal-body { padding: 15px; }
            .validation-scan-metrics { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .validation-scan-source .validation-scan-metrics { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        }
        @media (max-width: 380px) {
            .validation-scan-metrics, .validation-scan-source .validation-scan-metrics { grid-template-columns: minmax(0, 1fr); }
            .validation-scan-source-header { align-items: flex-start; flex-direction: column; gap: 4px; }
            .validation-scan-source-header span { text-align: left; }
        }
        @media (prefers-reduced-motion: reduce) {
            .validation-scan-metric { animation: none; transition: none; }
            .validation-scan-metric:hover { transform: none; }
        }

        .modal-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 20px 24px;
            border-bottom: 1px solid #edf2f7;
        }

        .modal-close {
            background: transparent;
            border: none;
            font-size: 20px;
            cursor: pointer;
            color: #667085;
        }

        .modal-body {
            padding: 24px;
        }

        .permissions-modal {
            display: flex;
            flex-direction: column;
            width: min(1240px, calc(100vw - 48px));
            max-height: min(90vh, 900px);
            overflow: hidden;
            border: 1px solid #e3eaf3;
            border-radius: 16px;
        }

        .permissions-modal-header {
            flex: 0 0 auto;
            padding: 20px 28px 16px;
            border-bottom: 1px solid #e8edf4;
            background: #fff;
        }

        .permissions-eyebrow {
            display: block;
            margin-bottom: 7px;
            color: #64748b;
            font-size: 11px;
            font-weight: 750;
            letter-spacing: .08em;
            text-transform: uppercase;
        }

        .permissions-title-row {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 20px;
        }

        .permissions-title-row h2 {
            margin: 0;
            color: #172b4d;
            font-size: 21px;
            line-height: 1.25;
        }

        .permissions-title-row p {
            margin: 5px 0 0;
            color: #64748b;
            font-size: 13px;
        }

        .permissions-title-row .modal-close {
            flex: 0 0 auto;
            width: 36px;
            height: 36px;
            border: 1px solid transparent;
            border-radius: 9px;
        }

        .permissions-title-row .modal-close:hover {
            border-color: #e2e8f0;
            background: #f8fafc;
        }

        .permissions-user-summary {
            display: flex;
            align-items: center;
            gap: 12px;
            margin-top: 16px;
        }

        .permissions-user-avatar {
            display: inline-flex;
            flex: 0 0 42px;
            align-items: center;
            justify-content: center;
            width: 42px;
            height: 42px;
            border: 1px solid #d5e5fb;
            border-radius: 12px;
            background: #eff6ff;
            color: #1759a7;
            font-size: 14px;
            font-weight: 800;
        }

        .permissions-user-identity {
            display: grid;
            min-width: 0;
            gap: 3px;
        }

        .permissions-user-identity strong {
            overflow: hidden;
            color: #1e293b;
            font-size: 14px;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        .permissions-user-identity > span {
            color: #718096;
            font-size: 12px;
        }

        .permissions-status-badge {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            padding: 6px 10px;
            border: 1px solid transparent;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 700;
            white-space: nowrap;
        }

        .permissions-user-summary > .permissions-status-badge {
            margin-left: auto;
        }

        .permissions-status-badge > span:first-child {
            width: 7px;
            height: 7px;
            border-radius: 50%;
            background: currentColor;
        }

        .permissions-status-badge > .edit-user-active-header-label {
            width: auto;
            height: auto;
            border-radius: 0;
            background: transparent;
        }

        .permissions-status-badge.is-active {
            border-color: #ccebd8;
            background: #f0fbf4;
            color: #187044;
        }

        .permissions-status-badge.is-inactive {
            border-color: #e2e8f0;
            background: #f8fafc;
            color: #64748b;
        }

        .permissions-summary {
            display: grid;
            grid-template-columns: repeat(3, minmax(105px, .7fr)) minmax(220px, 1.4fr);
            align-items: center;
            gap: 14px;
            margin-top: 16px;
            padding: 12px 14px;
            border: 1px solid #e6edf6;
            border-radius: 11px;
            background: #f8fafd;
        }

        .permissions-summary-item {
            display: grid;
            gap: 2px;
        }

        .permissions-summary-item strong {
            color: #1f3b61;
            font-size: 17px;
            line-height: 1.15;
        }

        .permissions-summary-item span,
        .permissions-summary-progress > div:first-child {
            color: #718096;
            font-size: 11px;
        }

        .permissions-summary-granted strong,
        .permissions-percent {
            color: #187044;
        }

        .permissions-summary-progress > div:first-child {
            display: flex;
            justify-content: space-between;
            gap: 8px;
            margin-bottom: 7px;
        }

        .permissions-progress-track {
            height: 7px;
            overflow: hidden;
            border-radius: 99px;
            background: #e4eaf2;
        }

        .permissions-progress-fill {
            display: block;
            height: 100%;
            border-radius: inherit;
            background: linear-gradient(90deg, #1d5fc5, #35a675);
            transition: width .2s ease;
        }

        .permissions-tabs {
            display: flex;
            flex: 0 0 auto;
            gap: 4px;
            padding: 0 28px;
            border-bottom: 1px solid #e8edf4;
            background: #fff;
        }

        .permissions-tab {
            position: relative;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            min-height: 48px;
            padding: 0 13px;
            border: 0;
            background: transparent;
            color: #64748b;
            font: inherit;
            font-size: 13px;
            font-weight: 650;
            cursor: pointer;
            white-space: nowrap;
        }

        .permissions-tab::after {
            position: absolute;
            right: 9px;
            bottom: -1px;
            left: 9px;
            height: 3px;
            border-radius: 3px 3px 0 0;
            background: transparent;
            content: "";
        }

        .permissions-tab:hover,
        .permissions-tab[aria-selected="true"] {
            color: #1759a7;
        }

        .permissions-tab[aria-selected="true"]::after {
            background: #2367d1;
        }

        .permissions-tab > span {
            font-size: 15px;
            line-height: 1;
        }

        .permissions-modal-content {
            flex: 1 1 auto;
            min-height: 0;
            overflow-y: auto;
            overscroll-behavior: contain;
            padding: 22px 28px;
            background: #fbfcfe;
        }

        .permissions-tab-panel {
            min-height: 100%;
        }

        .permissions-modal-footer {
            display: flex;
            flex: 0 0 auto;
            align-items: center;
            justify-content: space-between;
            gap: 14px;
            min-height: 70px;
            padding: 12px 28px;
            border-top: 1px solid #e6edf4;
            background: #fff;
        }

        .permissions-footer-summary {
            display: flex;
            align-items: center;
            gap: 10px;
            color: #52647b;
            font-size: 12px;
        }

        .permissions-footer-summary[hidden] {
            display: none;
        }

        .permissions-footer-summary strong {
            font-weight: 650;
        }

        .permissions-percent {
            font-weight: 800;
        }

        .permissions-footer-actions {
            display: flex;
            justify-content: flex-end;
            gap: 9px;
        }

        .permissions-footer-actions [hidden] {
            display: none;
        }

        .edit-user-section {
            padding: 18px 20px;
            border: 1px solid #e5ebf3;
            border-radius: 12px;
            background: #fff;
        }

        .edit-user-section + .edit-user-section {
            margin-top: 16px;
        }

        .edit-user-section-heading {
            display: flex;
            align-items: center;
            gap: 11px;
            margin-bottom: 17px;
        }

        .edit-user-section-icon {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 30px;
            height: 30px;
            border-radius: 9px;
            background: #eef5ff;
            color: #2367d1;
            font-size: 10px;
            font-weight: 800;
        }

        .edit-user-section-heading h3,
        .system-access-heading h3,
        .approval-departments h3 {
            margin: 0;
            color: #223b59;
            font-size: 14px;
        }

        .edit-user-section-heading p,
        .system-access-heading p,
        .approval-departments p {
            margin: 3px 0 0;
            color: #718096;
            font-size: 12px;
            line-height: 1.45;
        }

        .edit-user-fields {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 15px 18px;
        }

        .edit-user-field {
            display: grid;
            align-content: start;
            gap: 6px;
            min-width: 0;
        }

        .edit-user-field label {
            color: #43546b;
            font-size: 12px;
            font-weight: 700;
        }

        .edit-user-field input,
        .edit-user-field select {
            width: 100%;
            min-height: 42px;
            margin: 0;
            padding: 9px 11px;
            border: 1px solid #d7e0eb;
            border-radius: 8px;
            background: #fff;
            color: #25364b;
            font: inherit;
            font-size: 13px;
        }

        .edit-user-field input:focus,
        .edit-user-field select:focus {
            border-color: #5b91e5;
            outline: 3px solid rgba(35, 103, 209, .12);
        }

        .edit-user-field.is-readonly input {
            background: #f4f6f9;
            color: #718096;
            cursor: not-allowed;
        }

        .edit-user-field > small {
            color: #8492a6;
            font-size: 11px;
        }

        .edit-user-status-toggle {
            position: relative;
            display: flex;
            grid-column: 1 / -1;
            align-items: center;
            gap: 11px;
            min-height: 58px;
            padding: 10px 12px;
            border: 1px solid #e1e9f2;
            border-radius: 9px;
            background: #f8fafd;
            cursor: pointer;
        }

        .edit-user-status-toggle > input {
            position: absolute;
            width: 1px;
            height: 1px;
            opacity: 0;
        }

        .edit-user-status-check {
            display: inline-block;
            flex: 0 0 19px;
            width: 19px;
            height: 19px;
            border: 1px solid #b9c6d6;
            border-radius: 6px;
            background: #fff;
        }

        .edit-user-status-toggle > input:checked + .edit-user-status-check {
            border-color: #2367d1;
            background: #2367d1;
            box-shadow: inset 0 0 0 4px #fff;
        }

        .edit-user-status-toggle > input:focus-visible + .edit-user-status-check {
            outline: 3px solid rgba(35, 103, 209, .2);
            outline-offset: 2px;
        }

        .edit-user-status-toggle > span:nth-of-type(2) {
            display: grid;
            gap: 2px;
        }

        .edit-user-status-toggle strong {
            color: #33465e;
            font-size: 12px;
        }

        .edit-user-status-toggle small {
            color: #718096;
            font-size: 11px;
        }

        .edit-user-status-toggle > .permissions-status-badge {
            margin-left: auto;
        }

        .permission-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            grid-auto-rows: minmax(160px, auto);
            gap: 14px;
            margin: 0;
        }

        .module-permission-card {
            min-width: 0;
            padding: 14px;
            border: 1px solid #e1e8f0;
            border-radius: 11px;
            background: #fff;
            transition: border-color .16s ease, box-shadow .16s ease, transform .16s ease;
        }

        .module-permission-card:hover {
            transform: translateY(-1px);
            border-color: #c4d7f0;
            box-shadow: 0 5px 15px rgba(31, 65, 110, .06);
        }

        .module-permission-header {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 10px;
            min-height: 38px;
            margin-bottom: 10px;
            padding-bottom: 9px;
            border-bottom: 1px solid #edf1f6;
        }

        .module-permission-header > strong {
            min-width: 0;
            color: #203854;
            font-size: 13px;
            line-height: 1.4;
        }

        .module-select-all {
            display: inline-flex;
            flex: 0 0 auto;
            align-items: center;
            gap: 5px;
            color: #62748b;
            font-size: 10px;
            font-weight: 650;
            cursor: pointer;
            white-space: nowrap;
        }

        .module-permission-actions {
            display: grid;
            grid-template-columns: 1fr;
            gap: 4px;
        }

        .module-permission-action {
            display: flex;
            align-items: center;
            gap: 9px;
            min-height: 35px;
            padding: 6px 8px;
            border: 1px solid transparent;
            border-radius: 7px;
            color: #3e5067;
            font-size: 12px;
            line-height: 1.3;
            cursor: pointer;
        }

        .module-permission-action:hover {
            border-color: #e3ebf5;
            background: #f8fafd;
        }

        .module-permission-action input,
        .module-select-all input,
        .system-access-item input,
        .approval-stage-card input,
        .approval-department-grid input {
            width: 16px;
            height: 16px;
            flex: 0 0 16px;
            margin: 0;
            accent-color: #2367d1;
            cursor: pointer;
        }

        .module-permission-action > span {
            overflow-wrap: normal;
            word-break: normal;
        }

        .system-access-section {
            margin-top: 20px;
            padding: 17px;
            border: 1px solid #e1e8f0;
            border-radius: 12px;
            background: #fff;
        }

        .system-access-heading {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 14px;
            margin-bottom: 13px;
        }

        .system-access-actions {
            display: flex;
            flex: 0 0 auto;
            flex-wrap: wrap;
            justify-content: flex-end;
            gap: 7px;
        }

        .system-access-actions .btn {
            padding: 7px 10px;
            font-size: 11px;
        }

        .system-access-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(225px, 1fr));
            gap: 8px;
        }

        .system-access-item {
            display: flex;
            align-items: center;
            gap: 9px;
            min-width: 0;
            min-height: 42px;
            padding: 8px 10px;
            border: 1px solid #e3e9f1;
            border-radius: 8px;
            background: #fff;
            cursor: pointer;
            transition: border-color .15s ease, background .15s ease;
        }

        .system-access-item:hover {
            border-color: #bfd2ec;
            background: #f8fbff;
        }

        .system-access-item.is-allowed {
            border-color: #d3e9dc;
            background: #f8fcf9;
        }

        .system-access-name {
            overflow: hidden;
            min-width: 0;
            color: #34465c;
            font-size: 12px;
            font-weight: 650;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        .system-access-status {
            flex: 0 0 auto;
            margin-left: auto;
            padding: 3px 7px;
            border-radius: 999px;
            font-size: 10px;
            font-weight: 700;
        }

        .system-access-status.is-allowed {
            background: #e8f6ec;
            color: #187044;
        }

        .system-access-status.is-blocked {
            background: #f0f3f7;
            color: #6b7788;
        }

        .system-access-message {
            padding: 14px;
            border-radius: 8px;
            background: #f7f9fc;
            color: #718096;
            font-size: 12px;
        }

        .history-status-card {
            display: flex;
            align-items: center;
            gap: 12px;
            max-width: 360px;
            margin-bottom: 16px;
            padding: 14px;
            border: 1px solid #e1e8f0;
            border-radius: 10px;
            background: #fff;
        }

        .history-status-icon {
            display: grid;
            place-items: center;
            width: 36px;
            height: 36px;
            border-radius: 9px;
            background: #eef5ff;
            color: #2367d1;
            font-size: 19px;
        }

        .history-status-card > div {
            display: grid;
            gap: 3px;
        }

        .history-status-card > div span {
            color: #718096;
            font-size: 11px;
        }

        .history-status-card > div strong {
            color: #253b56;
            font-size: 13px;
        }

        .permissions-empty-state {
            display: grid;
            justify-items: center;
            gap: 7px;
            padding: 52px 20px;
            border: 1px dashed #d7e0eb;
            border-radius: 11px;
            background: #fff;
            text-align: center;
        }

        .permissions-empty-state > span {
            color: #96a6ba;
            font-size: 24px;
        }

        .permissions-empty-state strong {
            color: #3c506a;
            font-size: 13px;
        }

        .permissions-empty-state p {
            margin: 0;
            color: #7b8ba0;
            font-size: 12px;
        }

        .permissions-notice {
            margin-bottom: 14px;
            padding: 14px 16px;
            border: 1px solid #d7e5f7;
            border-radius: 10px;
            background: #f5f9ff;
            color: #36506e;
            font-size: 12px;
            line-height: 1.55;
        }

        .permissions-notice p {
            margin: 5px 0 0;
        }

        .permissions-notice.is-warning {
            border-color: #f3dfa9;
            background: #fffaf0;
            color: #845b0a;
        }

        .approval-stage-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 12px;
            margin-bottom: 18px;
        }

        .approval-stage-card {
            display: flex;
            align-items: flex-start;
            gap: 11px;
            padding: 14px;
            border: 1px solid #e1e8f0;
            border-radius: 10px;
            background: #fff;
            cursor: pointer;
        }

        .approval-stage-card > span {
            display: grid;
            gap: 5px;
        }

        .approval-stage-card strong {
            color: #304761;
            font-size: 13px;
        }

        .approval-stage-card small {
            color: #718096;
            font-size: 11px;
            line-height: 1.45;
        }

        .approval-departments {
            padding: 16px;
            border: 1px solid #e1e8f0;
            border-radius: 10px;
            background: #fff;
        }

        .approval-department-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
            gap: 7px 10px;
            margin-top: 12px;
        }

        .approval-department-grid label {
            display: flex;
            align-items: center;
            gap: 9px;
            min-height: 38px;
            padding: 7px 9px;
            border-radius: 7px;
            background: #f7f9fc;
            color: #3e5067;
            font-size: 12px;
            cursor: pointer;
        }

        .form-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 14px;
        }

        .form-grid .full {
            grid-column: 1 / -1;
        }

        .toggle-row {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            margin: 10px 0 12px;
        }

        .inline-toggle {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: 13px;
            color: #344054;
        }

        .permission-box {
            border: 1px solid #e7ebf2;
            border-radius: 10px;
            padding: 12px;
            background: #f8fafc;
        }

        .chip {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 6px 10px;
            border-radius: 999px;
            background: #edf5ff;
            color: #014DA1;
            font-size: 12px;
            font-weight: 700;
        }

        .note {
            padding: 16px;
            background: linear-gradient(135deg, #d4edda 0%, #c3e6cb 100%);
            border: 1px solid #b1dfbb;
            color: #155724;
            border-radius: 10px;
            margin-bottom: 20px;
            font-weight: 500;
            box-shadow: 0 4px 12px rgba(21, 87, 36, 0.1);
        }

        label {
            display: block;
            margin-bottom: 8px;
            color: #333;
            font-weight: 600;
            font-size: 14px;
        }

        input[type=text],
        input[type=email],
        input[type=password],
        select {
            width: 100%;
            padding: 12px 14px;
            border: 1px solid #e0e0e0;
            border-radius: 8px;
            margin-bottom: 16px;
            font-size: 14px;
            font-family: inherit;
            transition: all 0.3s ease;
            background: #f9f9f9;
        }

        input[type=text]:focus,
        input[type=email]:focus,
        input[type=password]:focus,
        select:focus {
            outline: none;
            border-color: #014DA1;
            background: white;
            box-shadow: 0 0 0 3px rgba(1, 77, 161, 0.1);
        }

        input[type=checkbox] {
            width: 16px;
            height: 16px;
            cursor: pointer;
            accent-color: #014DA1;
        }

        .btn {
            padding: 12px 18px;
            border-radius: 8px;
            border: none;
            cursor: pointer;
            font-size: 14px;
            font-weight: 600;
            transition: all 0.3s ease;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            white-space: nowrap;
        }

        .btn-primary {
            background: linear-gradient(135deg, #014DA1 0%, #0a5ecf 100%);
            color: white;
            border: none;
            box-shadow: 0 4px 12px rgba(1, 77, 161, 0.25);
        }

        .btn-primary:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 20px rgba(1, 77, 161, 0.35);
        }

        .btn-primary:active {
            transform: translateY(0);
        }

        .btn-danger {
            background: #e53935;
            color: white;
        }

        .btn-danger:hover {
            background: #d32f2f;
            transform: translateY(-2px);
        }

        .btn-secondary {
            background: #f5f5f5;
            color: #333;
            border: 1px solid #e0e0e0;
        }

        .btn-secondary:hover {
            background: #efefef;
            border-color: #d0d0d0;
        }

        .permission-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
            gap: 16px;
            margin-bottom: 20px;
        }

        .permission-card {
            border: 1px solid #e0e0e0;
            border-radius: 10px;
            padding: 16px;
            background: #fafafa;
            transition: all 0.3s ease;
        }

        .permission-card:hover {
            border-color: #014DA1;
            background: #f0f4ff;
            box-shadow: 0 4px 12px rgba(1, 77, 161, 0.08);
        }

        .permission-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 12px;
            padding-bottom: 12px;
            border-bottom: 2px solid #e0e0e0;
        }

        .permission-header strong {
            font-size: 15px;
            color: #1a1a1a;
        }

        .permission-actions {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 8px;
        }

        .permission-actions label {
            display: flex;
            align-items: center;
            gap: 8px;
            margin-bottom: 4px;
            font-size: 13px;
            font-weight: 500;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 16px;
            font-size: 14px;
        }

        thead {
            background: linear-gradient(135deg, #f5f5f5 0%, #efefef 100%);
        }

        th {
            padding: 14px;
            text-align: left;
            font-weight: 700;
            color: #333;
            border: 1px solid #e0e0e0;
        }

        td {
            padding: 14px;
            border: 1px solid #e0e0e0;
            color: #555;
        }

        tbody tr {
            transition: all 0.2s ease;
        }

        tbody tr:hover {
            background: #f9f9f9;
        }

        tbody tr:nth-child(even) {
            background: #fafafa;
        }

        .tab-buttons {
            display: flex;
            gap: 8px;
            margin-bottom: 16px;
            border-bottom: 2px solid #e0e0e0;
            padding-bottom: 12px;
        }

        .tab-buttons .btn {
            padding: 10px 16px;
            background: transparent;
            color: #666;
            border: none;
            border-bottom: 3px solid transparent;
            border-radius: 0;
            box-shadow: none;
            margin-bottom: -14px;
            font-weight: 600;
            font-size: 13px;
            transition: all 0.3s ease;
        }

        .tab-buttons .btn.active {
            color: #014DA1;
            border-bottom-color: #014DA1;
        }

        .tab-buttons .btn:hover {
            color: #014DA1;
            transform: none;
        }

        .summary-stats {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(140px, 1fr));
            gap: 12px;
            margin-bottom: 16px;
            padding-bottom: 16px;
            border-bottom: 1px solid #e0e0e0;
        }

        .stat-item {
            padding: 12px;
            background: linear-gradient(135deg, #f5f7fa 0%, #f0f2f5 100%);
            border-radius: 8px;
            text-align: center;
        }

        .stat-label {
            font-size: 12px;
            color: #666;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            margin-bottom: 4px;
        }

        .stat-value {
            font-size: 24px;
            font-weight: 700;
            color: #014DA1;
        }

        .form-group {
            margin-bottom: 16px;
        }

        .form-row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 16px;
        }

        @media (max-width: 640px) {
            .form-row {
                grid-template-columns: 1fr;
            }
        }

        .btn-group {
            display: flex;
            gap: 8px;
            margin-top: 16px;
            flex-wrap: wrap;
        }

        a {
            color: #014DA1;
            text-decoration: none;
            transition: all 0.3s ease;
            font-weight: 500;
        }

        a:hover {
            color: #0a5ecf;
            text-decoration: underline;
        }

        .inline-form {
            display: flex;
            gap: 8px;
            align-items: center;
            flex-wrap: wrap;
        }

        .inline-form select {
            flex: 1;
            min-width: 140px;
            margin-bottom: 0;
        }

        .inline-form .btn {
            margin-bottom: 0;
        }

        .section-title {
            font-size: 14px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: #666;
            margin: 16px 0 12px 0;
        }

        :root { --ink:#172033; --muted:#667085; --line:#e7edf5; --blue:#1769d1; --surface:rgba(255,255,255,.92); }
        body { background: radial-gradient(circle at 18% 0%, rgba(23,105,209,.10), transparent 28%), #f7f9fc; color:var(--ink); }
        .navbar { background:rgba(255,255,255,.9); color:var(--ink); border-bottom:1px solid var(--line); box-shadow:0 2px 18px rgba(15,23,42,.06); backdrop-filter:blur(14px); }
        .navbar-brand { color:var(--ink); }
        .btn-voltar { color:#1759a7; background:#eef5ff; border-color:#d7e7fb; }
        .btn-logout { color:#9b2c2c; background:#fff1f0; border-color:#f7d2ce; }
        .container { width:min(1440px, calc(100% - 48px)); max-width:none; padding:34px 0 52px; }
        .breadcrumb { color:var(--muted); font-size:12px; font-weight:700; letter-spacing:.04em; margin-bottom:10px; }
        .hero-copy h1 { font-size:36px; letter-spacing:-1px; }
        .hero-meta { color:var(--muted); font-size:13px; margin-top:12px; }
        .card { background:var(--surface); border:1px solid rgba(15,23,42,.07); box-shadow:0 2px 8px rgba(15,23,42,.03),0 16px 38px rgba(15,23,42,.05); }
        .summary-stats { gap:14px; }
        .summary-stats .stat-item { position:relative; min-height:108px; text-align:left; padding:17px 18px; overflow:hidden; background:#fff; border:1px solid var(--line); box-shadow:0 6px 18px rgba(15,23,42,.04); }
        .summary-stats .stat-item::after { content:''; position:absolute; right:-18px; bottom:-30px; width:90px; height:90px; border-radius:50%; background:rgba(23,105,209,.07); }
        .stat-icon { font-size:20px; margin-bottom:8px; }
        .stat-label { color:var(--muted); }
        .stat-value { font-size:30px; color:var(--ink); }
        .stat-note { color:var(--muted); font-size:12px; margin-top:4px; }
        .users-table th { background:#f5f8fc; }
        .user-avatar { flex:0 0 auto; display:flex; align-items:center; justify-content:center; font-size:12px; font-weight:800; background:#eaf2ff; color:#1559ae; }
        .user-row:nth-child(4n+2) .user-avatar { background:#f2eaff; color:#7043aa; }
        .user-row:nth-child(4n+3) .user-avatar { background:#e8f8ef; color:#157347; }
        .user-row:nth-child(4n+4) .user-avatar { background:#fff0df; color:#a45c13; }
        .status-pill.active { background:#e9f8ef; color:#167348; border-color:#c8ecd7; }
        .status-pill.inactive { background:transparent; color:#b42318; border:0; padding:0; font-size:18px; }
        .badge-level { border:1px solid #d7e7fb; }
        .table-actions-inline .chip { border-radius:8px; }
        .action-menu { position:relative; }
        .action-menu summary { list-style:none; cursor:pointer; width:30px; height:30px; display:grid; place-items:center; border:1px solid #dbe5f0; border-radius:8px; color:#475467; font-weight:800; }
        .action-menu summary::-webkit-details-marker { display:none; }
        .action-menu[open] summary { background:#eef5ff; color:#1559ae; }
        .action-menu-panel { position:absolute; right:0; top:36px; z-index:10; min-width:170px; padding:6px; background:#fff; border:1px solid #e3eaf3; border-radius:10px; box-shadow:0 12px 28px rgba(15,23,42,.14); }
        .action-menu-panel a { display:block; padding:8px 10px; border-radius:7px; color:#344054; font-size:13px; }
        .action-menu-panel a:hover { background:#f3f7fc; color:#1559ae; text-decoration:none; }
        @media (max-width:768px) { .container { width:min(100% - 28px, 1440px); } .hero-copy h1 { font-size:30px; } .navbar { padding:14px; } .navbar-menu { flex-wrap:wrap; } }

        :root {
            --ink: #142033;
            --muted: #718096;
            --line: #e6ebf2;
            --blue: #2367d1;
            --blue-soft: #edf4ff;
            --surface: rgba(255, 255, 255, .94);
            --green: #16805a;
            --orange: #b56618;
            --violet: #7650bb;
        }

        body {
            font-family: "Aptos", "Segoe UI", sans-serif;
            background: radial-gradient(circle at 12% 0%, rgba(35, 103, 209, .10), transparent 27%), radial-gradient(circle at 92% 18%, rgba(118, 80, 187, .06), transparent 22%), #f7f9fc;
            color: var(--ink);
        }

        .navbar {
            background: rgba(255, 255, 255, .88);
            color: var(--ink);
            border-bottom: 1px solid rgba(20, 32, 51, .08);
            box-shadow: 0 2px 18px rgba(15, 23, 42, .06);
            backdrop-filter: blur(16px);
        }

        .navbar-brand { color: var(--ink); letter-spacing: -.3px; }
        .navbar-brand::first-letter { color: var(--blue); }
        .btn-voltar { color: #1759a7; background: var(--blue-soft); border-color: #d7e7fb; }
        .btn-logout { color: #9b2c2c; background: #fff1f0; border-color: #f7d2ce; }
        .container { width: min(1800px, calc(100% - 48px)); max-width: none; padding: 38px 0 60px; }
        .page-header { align-items: flex-end; margin-bottom: 28px; }
        .breadcrumb { color: var(--muted); font-size: 12px; font-weight: 800; letter-spacing: .06em; text-transform: uppercase; margin-bottom: 12px; }
        .hero-copy h1 { font-size: 40px; letter-spacing: -1.4px; line-height: 1; }
        .page-subtitle { font-size: 16px; margin-top: 10px; }
        .hero-meta { color: var(--muted); font-size: 13px; margin-top: 14px; }
        .page-actions .btn-primary { padding: 13px 18px; border-radius: 10px; }
        .card { background: var(--surface); border: 1px solid rgba(15, 23, 42, .07); border-radius: 16px; box-shadow: 0 2px 8px rgba(15, 23, 42, .03), 0 16px 38px rgba(15, 23, 42, .05); }
        .summary-toolbar { margin-bottom: 14px; }
        .summary-title { font-size: 13px; letter-spacing: .08em; color: var(--muted); }
        .summary-stats { grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px; padding: 0; border: 0; }
        .summary-stats .stat-item { position: relative; min-height: 142px; text-align: left; padding: 18px; overflow: hidden; background: #fff; border: 1px solid var(--line); border-radius: 14px; box-shadow: 0 6px 18px rgba(15, 23, 42, .04); }
        .summary-stats .stat-item::after { content: ''; position: absolute; right: -18px; bottom: -30px; width: 100px; height: 100px; border-radius: 50%; background: rgba(35, 103, 209, .07); }
        .stat-icon { position: relative; z-index: 1; font-size: 20px; margin-bottom: 12px; }
        .stat-label { position: relative; z-index: 1; color: var(--muted); font-size: 11px; letter-spacing: .08em; }
        .stat-value { position: relative; z-index: 1; font-size: 32px; line-height: 1.1; color: var(--ink); margin-top: 3px; }
        .stat-note { position: relative; z-index: 1; color: var(--muted); font-size: 12px; margin-top: 7px; }
        .insight-panel { display: grid; grid-template-columns: minmax(230px, .8fr) minmax(280px, 1.2fr); gap: 28px; margin: 20px 0; padding: 20px 22px; border: 1px solid var(--line); border-radius: 14px; background: rgba(248, 251, 255, .78); }
        .insight-title { color: var(--ink); font-size: 14px; font-weight: 800; margin-bottom: 16px; }
        .distribution-row { display: grid; grid-template-columns: 88px 1fr 48px; gap: 10px; align-items: center; margin-top: 10px; color: #475467; font-size: 12px; }
        .distribution-track { height: 7px; overflow: hidden; border-radius: 99px; background: #e6edf7; }
        .distribution-track span { display: block; height: 100%; border-radius: inherit; background: linear-gradient(90deg, #2367d1, #5d91e5); }
        .distribution-value { text-align: right; font-weight: 800; color: var(--ink); }
        .users-section-heading { align-items: flex-end; }
        .users-section-heading h3 { font-size: 20px; letter-spacing: -.3px; }
        .section-heading .view-toggle { display: flex; gap: 4px; padding: 4px; border: 1px solid var(--line); border-radius: 10px; background: #f8fafc; }
        .view-toggle button { border: 0; border-radius: 7px; padding: 8px 11px; color: var(--muted); background: transparent; cursor: pointer; font-weight: 700; }
        .view-toggle button.active { color: var(--blue); background: #fff; box-shadow: 0 2px 6px rgba(15, 23, 42, .08); }
        .users-toolbar { padding: 14px; border: 1px solid var(--line); border-radius: 12px; background: #fbfcfe; }
        .users-toolbar .search-field { position: relative; }
        .users-toolbar .search-field::before { content: '⌕'; position: absolute; left: 14px; top: 10px; color: var(--muted); font-size: 20px; z-index: 1; }
        .users-toolbar .search-field input { height: 42px; border-color: var(--line); background: #fff; border-radius: 9px; }
        .users-toolbar .filter-group select { min-width: 142px; height: 42px; padding: 10px 12px; border-color: var(--line); background: #fff; border-radius: 9px; }
        .users-toolbar form.users-filter-form { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; width: 100%; margin: 0; }
        .users-toolbar form.users-filter-form .search-field { flex: 1 1 320px; min-width: 250px; }
        .users-toolbar form.users-filter-form .search-field input { height: 38px; padding-left: 38px; border-radius: 8px; font-size: 12px; }
        .users-toolbar form.users-filter-form .search-field::before { top: 8px; left: 12px; font-size: 18px; }
        .users-toolbar form.users-filter-form .filter-group { display: grid; flex: 3 1 820px; grid-template-columns: minmax(250px, 1.7fr) minmax(145px, .9fr) minmax(180px, 1.2fr) auto auto; min-width: 0; gap: 7px; }
        .users-toolbar form.users-filter-form .filter-group select { width: 100%; min-width: 0; height: 38px; padding: 8px 10px; border-radius: 8px; font-size: 12px; }
        .users-toolbar form.users-filter-form .filter-group .btn { height: 38px; padding: 8px 12px; white-space: nowrap; }
        .users-toolbar form.users-filter-form .results-count { flex: 0 0 auto; margin-left: auto; white-space: nowrap; }
        .bulk-toolbar { margin: 12px 0; padding: 13px 15px; border: 1px solid #cfe0fb; border-radius: 10px; background: #eef5ff; }
        .bulk-toolbar strong { color: #1759a7; }
        .users-table th[data-column-id] { position: relative; }
        .users-table th[data-column-id] .column-resizer { position:absolute; top:0; right:-4px; width:8px; height:100%; cursor:col-resize; z-index:5; }
        .users-table th[data-column-id][draggable="true"] { cursor:grab; }
        .users-table th[data-column-id].dragging { opacity:.55; }
        .users-table th[data-column-id].drag-over { box-shadow:inset 3px 0 #2367d1; }
        .users-table th[data-column-id] .column-label { display:inline-flex; align-items:center; gap:5px; }
        .column-chooser-actions { grid-column:1 / -1; display:flex; gap:7px; margin-top:6px; }
        .column-chooser-actions button { flex:1 1 0; min-height:34px; border:1px solid #d8e4f3; border-radius:8px; background:#f7faff; color:#1759a7; font:inherit; font-size:11px; font-weight:750; cursor:pointer; }
        .bulk-permissions-modal { width:min(720px, calc(100vw - 32px)); }
        .bulk-permissions-body { display:grid; gap:16px; padding:20px 24px; }
        .bulk-permissions-scope { display:grid; gap:6px; color:#52647b; font-size:12px; font-weight:650; }
        .bulk-permissions-scope select { width:100%; min-height:38px; padding:8px 10px; border:1px solid #dfe4eb; border-radius:7px; background:#fff; color:#34445a; font:inherit; }
        .bulk-permissions-body h3 { margin:0 0 8px; color:#17365d; font-size:14px; }
        .bulk-permissions-users { max-height:150px; overflow:auto; display:flex; flex-wrap:wrap; gap:6px; }
        .bulk-permissions-user { padding:6px 9px; border:1px solid #dce6f2; border-radius:999px; background:#f7faff; color:#315270; font-size:11px; font-weight:700; }
        .bulk-permissions-systems { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:8px; }
        .bulk-permissions-systems label { display:flex; align-items:center; gap:8px; min-height:38px; margin:0; padding:8px 10px; border:1px solid #dce5f0; border-radius:9px; background:#fff; color:#34445a; font-size:12px; cursor:pointer; }
        .bulk-permissions-systems input { width:16px; height:16px; accent-color:#2367d1; }
        .bulk-permissions-summary { padding:12px; border-left:3px solid #2367d1; background:#f3f7fc; color:#52647b; font-size:12px; }
        .bulk-permissions-summary strong { display:block; margin-bottom:4px; color:#17365d; }
        @media(max-width:640px){.bulk-permissions-systems{grid-template-columns:1fr}.bulk-permissions-modal{width:calc(100vw - 20px)}}
        .bulk-toolbar button { border-color: #bdd2f3; border-radius: 8px; color: #1759a7; }
        .table-wrapper { overflow: auto; max-width: 100%; border: 1px solid #dce5f0; border-radius: 13px; background: #fff; scrollbar-color: #b8c8dc #f1f5f9; scrollbar-width: thin; }
        .users-table { width: 100%; min-width: 100%; border-collapse: separate; border-spacing: 0; table-layout: auto; }
        #usersGrid .users-table { min-width: 1200px; }
        #usersGrid { width: 100%; }
        #usersGrid .users-table th[data-column-id="user"], #usersGrid .users-table td[data-column-id="user"] { min-width: 220px; }
        #usersGrid .users-table th[data-column-id="email"], #usersGrid .users-table td[data-column-id="email"] { min-width: 180px; }
        #usersGrid .users-table th[data-column-id="matricula"], #usersGrid .users-table td[data-column-id="matricula"] { min-width: 100px; }
        #usersGrid .users-table th[data-column-id="cpf"], #usersGrid .users-table td[data-column-id="cpf"] { min-width: 110px; }
        #usersGrid .users-table th[data-column-id="source"], #usersGrid .users-table td[data-column-id="source"] { min-width: 105px; }
        #usersGrid .users-table th[data-column-id="employment"], #usersGrid .users-table td[data-column-id="employment"] { min-width: 125px; }
        #usersGrid .users-table th[data-column-id="address"], #usersGrid .users-table td[data-column-id="address"] { min-width: 220px; }
        #usersGrid .users-table th[data-column-id="department"], #usersGrid .users-table td[data-column-id="department"] { min-width: 160px; }
        #usersGrid .users-table th[data-column-id="profile"], #usersGrid .users-table td[data-column-id="profile"] { min-width: 105px; }
        #usersGrid .users-table th[data-column-id="status"], #usersGrid .users-table td[data-column-id="status"] { min-width: 95px; }
        .users-table .column-hidden { display: none !important; }
        .column-chooser { position: relative; flex: 0 0 auto; }
        .column-chooser > summary { display: inline-flex; align-items: center; justify-content: center; min-height: 38px; padding: 8px 11px; border: 1px solid var(--line); border-radius: 8px; background: #fff; color: var(--ink); font-size: 12px; font-weight: 700; cursor: pointer; list-style: none; white-space: nowrap; }
        .column-chooser > summary::-webkit-details-marker { display: none; }
        .column-chooser-options { position: absolute; top: calc(100% + 6px); right: 0; z-index: 20; display: grid; grid-template-columns: repeat(2, minmax(130px, 1fr)); gap: 5px 12px; min-width: 310px; max-height: 320px; overflow: auto; padding: 12px; border: 1px solid var(--line); border-radius: 10px; background: #fff; box-shadow: 0 12px 30px rgba(15, 23, 42, .16); }
        .column-chooser-options label { display: flex; align-items: center; gap: 7px; margin: 0; color: var(--ink); font-size: 12px; white-space: nowrap; cursor: pointer; }
        .column-chooser-options input { margin: 0; accent-color: var(--blue); }
        .users-table th { position: sticky; top: 0; z-index: 2; padding: 12px 15px; background: #f3f7fc; color: #53647a; border-bottom: 1px solid #dce5f0; font-size: 10px; font-weight: 800; letter-spacing: .075em; text-transform: uppercase; white-space: nowrap; }
        .users-table td { padding: 11px 15px; border-bottom: 1px solid #edf1f6; color: #34445a; font-size: 12px; line-height: 1.45; vertical-align: middle; }
        .users-table tbody tr { background: #fff; transition: background .16s ease, box-shadow .16s ease; }
        .users-table tbody tr:nth-child(even) { background: #fbfcfe; }
        .users-table tbody tr:hover { background: #f1f7ff; box-shadow: inset 3px 0 #3479df; }
        .users-table tbody tr:last-child td { border-bottom: 0; }
        .users-table th:first-child, .users-table td:first-child { width: 42px; padding-left: 14px; padding-right: 7px; }
        .users-table input[type="checkbox"] { width: 15px; height: 15px; accent-color: #2367d1; vertical-align: middle; }
        .user-cell { display: flex; align-items: center; gap: 8px; min-width: 150px; }
        .user-avatar { flex: 0 0 36px; width: 36px; height: 36px; border: 1px solid #d5e5fb; border-radius: 10px; background: #eaf2ff; color: #1559ae; font-size: 11px; font-weight: 850; }
        .user-row:nth-child(4n+2) .user-avatar { border-color: #e4d8f6; background: #f3edfc; color: #7043aa; }
        .user-row:nth-child(4n+3) .user-avatar { border-color: #cdebd9; background: #eaf8ef; color: #157347; }
        .user-row:nth-child(4n+4) .user-avatar { border-color: #f3dfc6; background: #fff4e8; color: #a45c13; }
        .user-cell strong { display: block; max-width: 360px; overflow-wrap: anywhere; color: #1c2b40; font-size: 12px; font-weight: 800; }
        .user-cell small { display: block; margin-top: 2px; color: #78879a; font-size: 10px; }
        .users-table td[data-column-id="email"] { min-width: 180px; max-width: 340px; color: #53647a; overflow-wrap: anywhere; }
        .users-table td[data-column-id="matricula"], .users-table td[data-column-id="cpf"] { color: #53647a; font-variant-numeric: tabular-nums; white-space: nowrap; }
        .users-table td.cpf-cell { color: #53647a; font-variant-numeric: tabular-nums; white-space: nowrap; }
        .users-table td.user-address { min-width: 220px; max-width: 380px; color: #53647a; overflow-wrap: anywhere; white-space: normal; }
        .users-table td[data-column-id="status"] { white-space: nowrap; }
        .users-table th[data-column-id="actions"], .users-table td[data-column-id="actions"] { width: 164px; min-width: 164px; }
        .badge-level, .source-badge, .employment-badge, .department-badge { display: inline-flex; align-items: center; min-height: 23px; padding: 4px 8px; border: 1px solid transparent; border-radius: 999px; font-size: 10px; font-weight: 750; line-height: 1.2; white-space: nowrap; }
        .badge-level { border-color: #d7e7fb; background: #edf4ff; color: #1759a7; }
        .profile-level-1 { border-color: #dfe5ec; background: #f2f4f7; color: #536173; }
        .profile-level-2 { border-color: #cfe0fb; background: #edf4ff; color: #1759a7; }
        .profile-level-3 { border-color: #e4d8f6; background: #f4effb; color: #7043aa; }
        .profile-level-4 { border-color: #f4dfbb; background: #fff6e8; color: #9a5b05; }
        .profile-level-5 { border-color: #f3d0d0; background: #fff0f0; color: #a63232; }
        .profile-level-6 { border-color: #c9ece8; background: #e9f8f6; color: #13766f; }
        .profile-level-7 { border-color: #cce8f2; background: #eaf7fb; color: #176980; }
        .source-badge { border-color: #d7e7fb; background: #edf4ff; color: #1759a7; }
        .source-badge.source-secondary { border-color: #e4d8f6; background: #f4effb; color: #7043aa; }
        .employment-badge { border-color: #dce5ef; background: #f5f7fa; color: #53647a; }
        .department-badge { border-color: #d7e8e4; background: #eef7f5; color: #28685c; }
        .status-pill { display: inline-flex; align-items: center; gap: 6px; min-height: 24px; padding: 4px 9px; border: 1px solid transparent; border-radius: 999px; font-size: 10px; font-weight: 800; text-transform: none; letter-spacing: 0; white-space: nowrap; }
        .status-pill::before { content: '●'; font-size: 7px; }
        .status-pill.active { background: #e9f8ef; color: #167348; border-color: #c8ecd7; }
        .status-pill.inactive { background: #fff1ef; color: #a63232; border-color: #f2d2ce; padding: 4px 9px; font-size: 10px; }
        .status-pill.inactive::before { content: '●'; }
        .table-actions-inline { gap: 6px; white-space: nowrap; }
        .table-actions-inline .chip { display: inline-flex; flex: 0 0 auto; min-width: 86px; justify-content: center; padding: 6px 9px; border: 1px solid #d5e4f7; border-radius: 8px; background: #f3f8ff; color: #1759a7; font-size: 11px; font-weight: 750; white-space: nowrap; }
        .table-actions-inline .chip:hover { border-color: #a9c8ef; background: #eaf3ff; text-decoration: none; }
        .action-menu summary { width: 32px; height: 32px; border-radius: 8px; }
        .action-menu-panel { min-width: 190px; }
        .cards-view { display: none; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); gap: 12px; padding: 14px; }
        .cards-view.is-visible { display: grid; }
        .cards-view .user-card { min-height: 190px; border-radius: 12px; background: #fff; }
        .cards-view .user-actions { flex-direction: row; align-items: center; justify-content: space-between; }
        .list-view.is-hidden { display: none; }
        .pagination { justify-content: flex-end; }
        .pagination a { min-width: 34px; padding: 8px; border-color: var(--line); }
        .pagination a.active { background: var(--blue); border-color: var(--blue); }
        @media (max-width: 980px) { .summary-stats { grid-template-columns: repeat(2, minmax(0, 1fr)); } .insight-panel { grid-template-columns: 1fr; } .users-table { min-width: 1120px; } }
        @media (max-width: 640px) { .container { width: min(100% - 48px, 1800px); padding-top: 24px; } .page-header { align-items: stretch; } .hero-copy h1 { font-size: 32px; } .summary-stats { grid-template-columns: 1fr 1fr; } .summary-stats .stat-item { min-height: 126px; padding: 14px; } .users-section-heading { align-items: flex-start; flex-direction: column; } }

        .navbar-menu { gap: 10px; }
        .navbar-user { display: inline-flex; align-items: center; gap: 9px; padding: 4px 10px 4px 5px; border: 1px solid var(--line); border-radius: 999px; background: #fff; color: var(--ink); font-size: 12px; font-weight: 800; }
        .navbar-user-avatar { display: grid; place-items: center; width: 30px; height: 30px; border-radius: 50%; background: #142033; color: #fff; font-size: 11px; }
        .page-header::after { content: ''; display: block; width: 92px; height: 4px; margin-bottom: 2px; border-radius: 99px; background: linear-gradient(90deg, var(--blue), #77a4eb); opacity: .9; }
        .summary-stats .stat-item:nth-child(2) .stat-icon { color: var(--green); }
        .summary-stats .stat-item:nth-child(3) .stat-icon { color: #c0473e; }
        .summary-stats .stat-item:nth-child(4) .stat-icon { color: var(--violet); }
        .summary-stats .stat-item:hover { border-color: #cbdcf5; transform: translateY(-3px); box-shadow: 0 12px 26px rgba(35, 103, 209, .10); }
        .summary-stats .stat-item { transition: transform .22s ease, box-shadow .22s ease, border-color .22s ease; }
        .validation-card { border: 1px solid #f4c76d; background: #fffaf0; margin-bottom: 20px; }
        .validation-card strong { color: #8a5b00; }
        .validation-list { display: grid; gap: 14px; }
        .validation-row { display: grid; gap: 14px; padding: 17px; border: 1px solid #dbe5f1; border-left: 4px solid #3976cf; border-radius: 13px; background: linear-gradient(110deg, #f7faff 0, #fff 34%); box-shadow: 0 3px 12px rgba(20, 43, 77, .055); }
        .validation-row.review { border-color: #f1b5ae; border-left-color: #c24135; background: linear-gradient(110deg, #fff6f4 0, #fff 38%); }
        .validation-person { display: grid; grid-template-columns: auto minmax(0, 1fr) auto; align-items: start; gap: 12px; }
        .validation-select { width: 18px; height: 18px; margin: 3px 0 0; accent-color: #2367d1; cursor: pointer; }
        .validation-person-details { min-width: 0; }
        .validation-person-details > strong { display: block; color: #173b68; font-size: 16px; font-weight: 800; line-height: 1.35; overflow-wrap: anywhere; }
        .validation-meta { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 8px; }
        .validation-meta span { padding: 4px 8px; border: 1px solid #e2eaf4; border-radius: 7px; background: #f3f7fc; color: #52647b; font-size: 11px; font-weight: 650; }
        .validation-badges { display: flex; flex-wrap: wrap; justify-content: flex-end; gap: 6px; }
        .validation-row .badge { padding: 6px 10px; border: 1px solid #cfe0fb; border-radius: 999px; background: #eaf2ff; color: #2059a5; font-size: 10px; font-weight: 800; letter-spacing: .045em; }
        .validation-row.review .badge { border-color: #f3c4bf; background: #fff0ed; color: #a3372d; }
        .validation-fields { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; }
        .validation-fields > label { display: grid; align-content: start; gap: 6px; min-width: 0; color: #315b8d; font-size: 12px; font-weight: 800; }
        .validation-row input[type="text"], .validation-row select { width: 100%; min-width: 0; min-height: 42px; padding: 9px 11px; border: 1px solid #ccd9e9; border-radius: 9px; background: #fff; color: #243b53; font: inherit; font-size: 13px; font-weight: 600; }
        .validation-row input[type="text"]:focus, .validation-row select:focus { border-color: #3479df; outline: 0; box-shadow: 0 0 0 3px rgba(35, 103, 209, .13); }
        .validation-origin { display: grid; gap: 5px; padding: 10px 12px; border-radius: 9px; background: #f1f5fa; color: #52647b; font-size: 12px; line-height: 1.5; overflow-wrap: anywhere; }
        .validation-origin strong { color: #354b66; }
        .validation-origin .muted { color: #748399; }
        .validation-warning { padding: 10px 12px; border: 1px solid #f1c66d; border-radius: 9px; background: #fff8e6; color: #805600; font-size: 12px; font-weight: 700; line-height: 1.5; }
        @media (max-width: 850px) { .validation-fields { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        @media (max-width: 1020px) {
            .permission-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .permissions-summary { grid-template-columns: repeat(3, minmax(90px, .7fr)) minmax(170px, 1.2fr); gap: 10px; }
        }
        @media (max-width: 560px) {
            #validationModal .modal-panel-lg, #offboardingModal .modal-panel-lg { width: calc(100vw - 20px); max-height: calc(100dvh - 20px); }
            #validationModal.modal-backdrop, #offboardingModal.modal-backdrop { padding: 10px; }
            #validationModal .modal-body { padding: 14px; }
            #validationModal .modal-header { align-items: flex-start; padding: 16px; }
            #offboardingModal .modal-body { padding: 14px; }
            #offboardingModal .modal-header { align-items: flex-start; padding: 16px; }
            .validation-row { padding: 13px; gap: 12px; }
            .validation-person { grid-template-columns: auto minmax(0, 1fr); gap: 9px; }
            .validation-badges { grid-column: 2; justify-content: flex-start; }
            .validation-fields { grid-template-columns: 1fr; gap: 10px; }
            #permissionsModal.modal-backdrop { padding: 10px; }
            #permissionsModal .permissions-modal { width: calc(100vw - 20px); max-height: 94dvh; }
            .permissions-modal-header { padding: 15px 16px 13px; }
            .permissions-title-row h2 { font-size: 18px; }
            .permissions-user-summary { gap: 9px; margin-top: 12px; }
            .permissions-user-avatar { flex-basis: 36px; width: 36px; height: 36px; }
            .permissions-user-identity > span { max-width: 190px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
            .permissions-summary { grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 9px; margin-top: 12px; padding: 10px; }
            .permissions-summary-progress { grid-column: 1 / -1; }
            .permissions-tabs { gap: 0; overflow-x: auto; padding: 0 10px; }
            .permissions-tab { min-height: 44px; padding: 0 10px; font-size: 12px; }
            .permissions-modal-content { padding: 14px; }
            .permissions-modal-footer { align-items: stretch; flex-direction: column; gap: 9px; padding: 10px 14px; }
            .permissions-footer-summary { justify-content: space-between; }
            .permissions-footer-actions { width: 100%; }
            .permissions-footer-actions .btn { flex: 1 1 0; padding: 9px 8px; font-size: 12px; }
            .permission-grid { grid-template-columns: minmax(0, 1fr); grid-auto-rows: auto; gap: 10px; }
            .edit-user-fields { grid-template-columns: minmax(0, 1fr); gap: 12px; }
            .edit-user-status-toggle { grid-column: auto; }
            .edit-user-section { padding: 14px; }
            .system-access-heading { align-items: stretch; flex-direction: column; }
            .system-access-actions { justify-content: flex-start; }
            .system-access-actions .btn { flex: 1 1 0; }
            .system-access-grid { grid-template-columns: minmax(0, 1fr); }
            .approval-stage-grid { grid-template-columns: minmax(0, 1fr); }
        }
        .users-toolbar .btn-secondary { height: 42px; padding: 10px 14px; }
        .users-toolbar .filter-group { align-items: center; }
        input[type=text], input[type=email], input[type=password], select { color: var(--ink); }
        input[type=text]::placeholder, input[type=email]::placeholder { color: #a0aec0; }
        button:focus-visible, a:focus-visible, input:focus-visible, select:focus-visible, summary:focus-visible { outline: 3px solid rgba(35, 103, 209, .25); outline-offset: 2px; }
        .btn, .btn-voltar, .btn-logout, .view-toggle button, .bulk-toolbar button { transition: transform .18s ease, box-shadow .18s ease, background .18s ease, border-color .18s ease; }
        .btn-secondary:hover { transform: translateY(-1px); border-color: #b9cdec; background: #f4f8ff; color: #1759a7; }
        .btn-primary { background: linear-gradient(135deg, #1d5fc5, #3479df); }
        .btn-primary:hover { transform: translateY(-2px); box-shadow: 0 10px 24px rgba(35, 103, 209, .24); }
        .users-table tbody tr:last-child td { border-bottom: 0; }
        .users-table tbody tr:hover .user-avatar { transform: scale(1.06); }
        .user-avatar { transition: transform .18s ease; }
        .user-card:hover { border-color: #cbdcf5; box-shadow: 0 12px 26px rgba(35, 103, 209, .10); transform: translateY(-3px); }
        .empty-state { margin-top: 14px; background: #fff; }
        .admin-overview { display: grid; gap: 7px; margin: -12px 0 20px; }
        .admin-overview-row { display: flex; align-items: center; flex-wrap: wrap; gap: 8px 18px; min-height: 36px; padding: 7px 11px; border: 1px solid var(--line); border-radius: 9px; background: rgba(255, 255, 255, .72); color: var(--muted); font-size: 12px; }
        .admin-overview-label { color: var(--ink); font-weight: 750; }
        .admin-overview-item { white-space: nowrap; }
        .admin-overview-item strong { margin-left: 3px; color: var(--ink); font-weight: 750; }
        .admin-overview-actions { display: inline-flex; align-items: center; gap: 8px; margin-left: auto; }
        .admin-overview-actions form { margin: 0; }
        .secondary-upload-form { display: flex; align-items: center; gap: 7px; }
        .secondary-upload-dropzone { position: relative; display: grid; gap: 2px; min-width: 250px; padding: 6px 10px; border: 1px dashed #b9c9dc; border-radius: 7px; background: #fff; color: #52647b; cursor: pointer; line-height: 1.25; }
        .secondary-upload-dropzone input[type="file"] { position: absolute; inset: 0; width: 100%; height: 100%; opacity: 0; cursor: pointer; }
        .secondary-upload-dropzone:focus-within { outline: 3px solid rgba(35, 103, 209, .2); outline-offset: 2px; }
        .secondary-upload-dropzone.is-dragover { border-color: #3479df; background: #eef5ff; }
        .secondary-upload-title { font-size: 11px; font-weight: 750; }
        .secondary-upload-filename { overflow: hidden; color: #78879a; font-size: 10px; text-overflow: ellipsis; white-space: nowrap; }
        .admin-overview-action { padding: 4px 8px; border: 1px solid #d7e7fb; border-radius: 6px; background: #f4f8ff; color: #1759a7; font: inherit; font-size: 11px; font-weight: 700; cursor: pointer; }
        .admin-overview-action:hover { background: #eaf2ff; }
        .admin-overview-action:disabled { opacity: .55; cursor: not-allowed; }
        .admin-overview-row--validation { background: #fffdf8; border-color: #f2e5c8; }
        .summary-modal-distribution { margin-top: 18px; padding-top: 16px; border-top: 1px solid var(--line); }
        .summary-modal-distribution .insight-panel { margin: 0; padding: 0; border: 0; background: transparent; }
        .summary-modal-distribution .insight-title { margin-bottom: 10px; }
        @media (max-width: 760px) {
            .navbar-brand { font-size: 18px; }
            .navbar-user { display: none; }
            .navbar-menu { width: 100%; justify-content: space-between; }
            .page-header::after { display: none; }
            .users-toolbar form.users-filter-form { display: grid; grid-template-columns: minmax(0, 1fr); }
            .users-toolbar form.users-filter-form .search-field { min-width: 0; width: 100%; }
            .users-toolbar form.users-filter-form .filter-group { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); width: 100%; }
            .users-toolbar form.users-filter-form .results-count { justify-self: start; margin-left: 0; }
            .admin-overview { margin-top: -6px; }
            .admin-overview-row { gap: 7px 12px; }
            .admin-overview-actions { width: 100%; margin-left: 0; flex-wrap: wrap; }
            .secondary-upload-form { width: 100%; flex-wrap: wrap; }
            .secondary-upload-dropzone { width: 100%; min-width: 0; }
            .column-chooser-options { right: auto; left: 0; grid-template-columns: 1fr 1fr; min-width: min(310px, calc(100vw - 56px)); }
        }
        .permissions-modal .permission-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); grid-auto-rows: minmax(160px, auto); }
        @media (max-width: 1020px) {
            .permissions-modal .permission-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        }
        @media (max-width: 560px) {
            .permissions-modal .permission-grid { grid-template-columns: minmax(0, 1fr); grid-auto-rows: auto; }
        }
        @media (min-width: 761px) and (max-width: 1100px) {
            .users-toolbar form.users-filter-form .search-field { flex: 1 1 100%; min-width: 0; }
            .users-toolbar form.users-filter-form .filter-group { flex: 1 1 100%; }
        }
        .page-header { align-items: center; justify-content: flex-end; margin-bottom: 18px; }
        .page-header::after { display: none; }
        .hero-copy h1 { font-size: 30px; letter-spacing: -.6px; line-height: 1.15; }
        .breadcrumb { margin-bottom: 7px; }
        .page-subtitle { margin-top: 6px; font-size: 14px; }
        .hero-meta { display: none; }
        .page-actions .btn-primary { min-height: 40px; padding: 10px 14px; }
        .user-import-panel { margin: 0 0 20px; overflow: visible; border: 1px solid #e1e6ed; border-radius: 10px; background: #fff; }
        .user-import-summary { display: flex; align-items: center; gap: 11px; min-height: 62px; padding: 10px 14px; list-style: none; cursor: pointer; }
        .user-import-summary::-webkit-details-marker { display: none; }
        .user-import-summary:hover { background: #fafbfd; }
        .user-import-icon { display: grid; flex: 0 0 32px; place-items: center; width: 32px; height: 32px; border: 1px solid #e1e6ed; border-radius: 8px; color: #53647a; font-size: 17px; }
        .user-import-title { display: grid; gap: 2px; }
        .user-import-title strong { color: #263547; font-size: 13px; font-weight: 700; }
        .user-import-title small { color: #748195; font-size: 11px; }
        .user-import-toggle { display: inline-flex; align-items: center; gap: 8px; margin-left: auto; color: #617086; font-size: 11px; font-weight: 650; }
        .user-import-close-label { display: none; }
        .user-import-panel[open] .user-import-open-label { display: none; }
        .user-import-panel[open] .user-import-close-label { display: inline; }
        .user-import-chevron { color: #8491a2; font-size: 16px; transition: transform .16s ease; }
        .user-import-panel[open] .user-import-chevron { transform: rotate(180deg); }
        .user-import-content { padding: 0 14px 14px; }
        .user-import-content .admin-overview-row--validation { min-height: 0; padding: 12px 0 0; border: 0; border-top: 1px solid #edf0f4; border-radius: 0; background: transparent; gap: 8px 14px; }
        .user-import-content .admin-overview-label { color: #48576a; }
        .user-import-content .admin-overview-item { color: #748195; }
        .user-import-content .admin-overview-item strong { color: #34445a; }
        .user-import-content .admin-overview-actions { gap: 8px; }
        .user-import-content .secondary-upload-dropzone { border-color: #d7dee8; border-radius: 7px; }
        .user-import-content .admin-overview-action { border-color: #d8dee8; border-radius: 7px; background: #fff; color: #34445a; }
        .user-import-content .admin-overview-action:hover { background: #f5f7fa; }
        .offboarding-review-panel { margin-top: 14px; padding-top: 13px; border-top: 1px solid #edf0f4; }
        .offboarding-review-panel h3 { margin: 0 0 5px; color: #34445a; font-size: 14px; }
        .offboarding-review-panel > p { margin: 0 0 10px; color: #748195; font-size: 12px; }
        .offboarding-review-panel table { width: 100%; }
        .offboarding-review-panel td small { display: block; margin-top: 3px; color: #748195; }
        .offboarding-review-actions { display: flex; flex-wrap: wrap; gap: 6px; min-width: 220px; }
        .offboarding-review-actions .btn { padding: 7px 10px; font-size: 11px; }
        .user-management-card { margin: 0; padding: 0; border: 0; border-radius: 0; background: transparent; box-shadow: none; }
        .users-section-heading { align-items: center; justify-content: space-between; gap: 12px; margin: 0 0 12px; }
        .users-heading-title { display: flex; align-items: baseline; flex-wrap: wrap; gap: 10px; }
        .users-heading-title h2 { margin: 0; color: #253448; font-size: 19px; font-weight: 720; letter-spacing: -.2px; }
        .users-heading-title .results-count { margin: 0; color: #778396; font-size: 12px; font-weight: 500; }
        .users-section-heading .view-toggle { flex: 0 0 auto; }
        .users-toolbar { margin: 0 0 10px; padding: 0; border: 0; background: transparent; }
        .users-toolbar form.users-filter-form { display: block; width: 100%; margin: 0; }
        .users-toolbar-main { display: flex; align-items: center; gap: 8px; width: 100%; }
        .users-toolbar-main .search-field { position: relative; flex: 1 1 auto; min-width: 260px; }
        .users-toolbar-main .search-field::before { content: '⌕'; position: absolute; top: 8px; left: 12px; z-index: 1; color: #8491a2; font-size: 18px; }
        .users-toolbar-main .search-field input { width: 100%; height: 40px; margin: 0; padding: 8px 12px 8px 38px; border: 1px solid #dfe4eb; border-radius: 8px; background: #fff; color: #34445a; font-size: 13px; }
        .users-toolbar-main .search-field input:focus { border-color: #9ab2d3; outline: 2px solid rgba(35, 103, 209, .1); }
        .secondaryd-filter-menu, .users-toolbar-main .column-chooser { position: relative; flex: 0 0 auto; }
        .users-toolbar-main .toolbar-control { display: inline-flex; align-items: center; justify-content: center; gap: 7px; min-height: 40px; padding: 8px 12px; border: 1px solid #dfe4eb; border-radius: 8px; background: #fff; color: #475569; font-size: 12px; font-weight: 650; list-style: none; white-space: nowrap; cursor: pointer; }
        .users-toolbar-main .toolbar-control::-webkit-details-marker { display: none; }
        .users-toolbar-main .toolbar-control:hover { border-color: #c8d1dd; background: #fafbfd; }
        .secondaryd-filter-menu[open] > .toolbar-control { border-color: #c8d1dd; background: #f7f9fc; color: #34445a; }
        .secondaryd-filter-popover { position: absolute; top: calc(100% + 7px); left: 0; z-index: 40; display: grid; grid-template-columns: repeat(3, minmax(150px, 1fr)); gap: 12px; width: min(670px, calc(100vw - 48px)); padding: 14px; border: 1px solid #e0e5ec; border-radius: 10px; background: #fff; box-shadow: 0 12px 28px rgba(20, 32, 51, .12); }
        .secondaryd-filter-field { display: grid; gap: 5px; margin: 0; color: #657388; font-size: 11px; font-weight: 650; }
        .secondaryd-filter-field select { width: 100%; min-width: 0; height: 38px; margin: 0; padding: 8px 10px; border: 1px solid #dfe4eb; border-radius: 7px; background: #fff; color: #34445a; font-size: 12px; }
        .clear-user-filters { grid-column: 1 / -1; justify-self: end; color: #596a80; font-size: 11px; font-weight: 650; text-decoration: none; }
        .clear-user-filters:hover { color: #1759a7; text-decoration: underline; }
        .secondaryd-filter-apply { grid-column: 1 / -1; justify-self: end; }
        .users-toolbar-main .column-chooser > summary { min-height: 40px; padding: 8px 12px; }
        .users-toolbar-main .column-chooser-options { top: calc(100% + 7px); }
        #usersGrid .users-table th { background: #f6f7f9; color: #667085; border-bottom-color: #e5e8ed; font-size: 10px; letter-spacing: .04em; }
        #usersGrid .users-table td { color: #475467; }
        #usersGrid .users-table tbody tr:nth-child(even) { background: #fcfcfd; }
        #usersGrid .users-table tbody tr:hover { background: #f7f9fc; box-shadow: inset 2px 0 #9aa8ba; }
        #usersGrid .user-cell strong { color: #253448; }
        #usersGrid .badge-level, #usersGrid .source-badge, #usersGrid .employment-badge, #usersGrid .department-badge { border-color: #e2e6ec; background: #f7f8fa; color: #596579; }
        #usersGrid .status-pill.active { border-color: #e0ebe3; background: #f4f8f5; color: #4b7055; }
        #usersGrid .status-pill.inactive { border-color: #e7e3e1; background: #f7f5f4; color: #786e69; }
        @media (max-width: 760px) {
            .page-header { align-items: flex-start; }
            .user-import-summary { min-height: 58px; padding: 9px 10px; }
            .user-import-content { padding: 0 10px 10px; }
            .user-import-content .admin-overview-row--validation { align-items: flex-start; }
            .user-import-content .admin-overview-actions { width: 100%; flex-wrap: wrap; margin-left: 0; }
            .user-import-content .secondary-upload-form { width: 100%; flex-wrap: wrap; }
            .user-import-content .secondary-upload-dropzone { width: 100%; min-width: 0; }
            .users-section-heading { align-items: flex-start; }
            .users-toolbar-main { display: grid; grid-template-columns: minmax(0, 1fr) auto auto; }
            .users-toolbar-main .search-field { grid-column: 1 / -1; min-width: 0; }
            .secondaryd-filter-menu { position: relative; }
            .secondaryd-filter-popover { position: absolute; top: calc(100% + 7px); right: auto; left: 0; grid-template-columns: minmax(0, 1fr); width: min(670px, calc(100vw - 48px)); margin-top: 0; }
            .clear-user-filters { grid-column: auto; justify-self: start; }
        }
    </style>
</head>

<body>
    <nav class="navbar">
        <div class="navbar-brand">
            Administração / Usuários
        </div>
        <div class="navbar-menu">
            <?php $adminDisplayName = $_SESSION['nome'] ?? $_SESSION['login'] ?? 'Administrador'; ?>
            <div class="navbar-user"><span class="navbar-user-avatar"><?php echo e(userInitials($adminDisplayName)); ?></span><span><?php echo e($adminDisplayName); ?></span></div>
            <a href="index.php" class="btn-voltar">← Voltar ao Painel</a>
            <a href="intranet_login.php?logout=true" class="btn-logout">Sair</a>
        </div>
    </nav>

    <div class="container">
        <div class="page-header">
            <div class="page-actions">
                <button type="button" class="btn btn-primary" onclick="openCreateModal()">＋ Novo usuário</button>
            </div>
        </div>

        <?php if ($message && !$validationScanCompleted) echo '<div class="note">' . htmlspecialchars($message) . '</div>'; ?>

        <details class="user-import-panel" <?php echo isset($action) && in_array($action, ['detect_validation', 'resolve_offboarding', 'resolve_offboarding_bulk'], true) ? 'open' : ''; ?>>
            <summary class="user-import-summary">
                <span class="user-import-icon" aria-hidden="true">⇧</span>
                <span class="user-import-title">
                    <strong>Importação de usuários</strong>
                    <small><?php echo $employeeSourceReferenceMode ? 'Fonte local de referência: registros locais, sem consulta a fontes externas.' : 'Planilhas, detecção e validação de cadastros.'; ?></small>
                </span>
                <span class="user-import-toggle">
                    <span class="user-import-open-label">Abrir seção</span>
                    <span class="user-import-close-label">Recolher</span>
                    <span class="user-import-chevron" aria-hidden="true">⌄</span>
                </span>
            </summary>
            <div class="user-import-content">
            <div class="admin-overview-row admin-overview-row--validation" aria-label="Indicadores de validação">
                <span class="admin-overview-label">Validação</span>
                <span class="admin-overview-item">Novos<strong><?php echo $validationCount - $validationCorrectionCount; ?></strong></span>
                <span class="admin-overview-item">Correções<strong><?php echo $validationCorrectionCount; ?></strong></span>
                <span class="admin-overview-item">Aprovados hoje<strong><?php echo $validationApprovedToday; ?></strong></span>
                <span class="admin-overview-item">Revisar<strong><?php echo $validationReviewCount; ?></strong></span>
                <div class="admin-overview-actions">
                    <form method="post" id="secondaryValidationScanForm" class="secondary-upload-form" enctype="multipart/form-data">
                        <input type="hidden" name="csrf_token" value="<?php echo e(getCsrfToken()); ?>">
                        <input type="hidden" name="action" value="detect_validation">
                        <label class="secondary-upload-dropzone" id="secondaryUploadDropzone" for="secondarySpreadsheetFile">
                            <input type="file" name="secondary_file" id="secondarySpreadsheetFile" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" <?php echo $canDetectValidation ? '' : 'disabled'; ?>>
                            <span class="secondary-upload-title">Arraste a planilha .xlsx ou clique para selecionar</span>
                            <span class="secondary-upload-filename" id="secondaryUploadFileName" aria-live="polite">Colunas: Matrícula, CPF, Nome, Cargo e Setor</span>
                        </label>
                        <button type="submit" class="admin-overview-action" title="<?php echo $employeeSourceReferenceMode ? 'Gera registros locais de referência sem acessar ou alterar contas existentes' : 'Analisa a planilha enviada ou, sem arquivo, consulta os arquivos configurados'; ?>" <?php echo $canDetectValidation ? '' : 'disabled'; ?>>Detectar novos</button>
                    </form>
                    <button type="button" class="admin-overview-action" onclick="openModal('validationModal')">Pendências (<?php echo $validationCount; ?>)</button>
                </div>
                <span id="secondaryScanStatus" class="muted" role="status" aria-live="polite"></span>
            </div>
            <section class="offboarding-review-panel" aria-labelledby="offboardingReviewHeading">
                <h3 id="offboardingReviewHeading">Revisão de possíveis desligamentos</h3>
                <p><?php echo $employeeSourceReferenceMode ? 'Sem fonte de desligamentos configurada: nenhuma conta é inativada nem comparada com fontes externas.' : 'Quem aparece na lista de desligamentos é inativado automaticamente quando matrícula e usuário são únicos. Ausências ou ambiguidades ficam para validação manual.'; ?></p>
                <?php if ($offboardingPending === []): ?>
                    <p class="muted"><?php echo $employeeSourceReferenceMode ? 'A validação com registros locais de referência não cria nem processa revisões de desligamento.' : 'Nenhum funcionário aguarda revisão. Execute “Detectar novos” sem enviar planilha para comparar as duas fontes.'; ?></p>
                <?php else: ?>
                    <button type="button" class="admin-overview-action" onclick="openModal('offboardingModal')">
                        Revisar desligamentos (<?php echo count($offboardingPending); ?>)
                    </button>
                <?php endif; ?>
            </section>
            </div>
        </details>

        <?php
        // Se pediu edição de permissões para um usuário específico
        if (isset($_GET['edit_permissions']) && is_numeric($_GET['edit_permissions'])) {
            $edit_id = intval($_GET['edit_permissions']);
            $edit_conn = intranetDatabase();
            if ($edit_conn->connect_error) {
                $edit_user = null;
            } else {
                $edit_conn->set_charset('utf8mb4');
                $stmt = $edit_conn->prepare("SELECT u.id, u.login, u.nome, u.email, u.matricula, u.nivel, u.ativo, u.departamento_id, u.permissions, u.funcionario, u.setor, u.cargo, d.nome AS departamento_nome FROM usuarios u LEFT JOIN departamentos d ON d.id = u.departamento_id WHERE u.id = ?");
                $stmt->bind_param('i', $edit_id);
                $stmt->execute();
                $edit_user = $stmt->get_result()->fetch_assoc();
                $stmt->close();
            }

            $renderPermissionsModal = false;
            if (is_array($edit_user)) {
                $renderPermissionsModal = true;
                $edit_login = $edit_user['login'] ?? '';
                $edit_nome = $edit_user['nome'] ?? '';
                $edit_email = $edit_user['email'] ?? '';
                $edit_matricula = $edit_user['matricula'] ?? '';
                $edit_nivel = $edit_user['nivel'] ?? 1;
                $edit_departamento_id = $edit_user['departamento_id'] ?? '';
                $edit_id_field = $edit_user['id'] ?? 0;
                $edit_ativo = !empty($edit_user['ativo']);
                $statusHistory = $statusHistoryReady ? loadUserStatusHistory($edit_conn, (int)$edit_user['id']) : [];
                $edit_funcionario = !empty($edit_user['funcionario']);
                $edit_is_admin = ((int)($edit_user['nivel'] ?? 1)) === 5;
                $approvalAssignmentTarget = isApprovalDepartmentAssignmentTarget($edit_user);
                $approvalDepartmentsReady = false;
                $approvalDepartmentIds = [];
                $approvalStages = [];
                if ($approvalAssignmentTarget) {
                    if (ensureApprovalDepartmentAccessSchema($edit_conn)) {
                        try {
                            $approvalDepartmentIds = loadApprovalDepartmentIds($edit_conn, (int)$edit_user['id'], $edit_user);
                            $approvalStages = loadApprovalStages($edit_conn, (int)$edit_user['id']);
                            $approvalDepartmentsReady = true;
                        } catch (Throwable $exception) {
                            error_log('Could not load approval departments for user ' . (int)$edit_user['id'] . ': ' . $exception->getMessage());
                            $message = 'Não foi possível carregar as etapas e departamentos de aprovação.';
                        }
                    } else {
                        error_log('Approval department schema could not be initialized: ' . $edit_conn->error);
                        $message = 'Não foi possível carregar as etapas e departamentos de aprovação.';
                    }
                }

                $permissions_raw = $edit_user['permissions'] ?? [];
                $existing_permissions = normalizeUserPermissions($permissions_raw);
                $defaultPermissionsForEdit = getDefaultPermissionsForLevel((int)$edit_nivel);
                $defaultRhPermissionsForEdit = defaultRhModulePermissionsForUser(
                    (int)$edit_nivel,
                    (string)($edit_user['setor'] ?? ''),
                    (string)($edit_user['cargo'] ?? ''),
                    (string)($edit_user['departamento_nome'] ?? '')
                );
                if ((int)$edit_nivel !== 5 && isRequestLeaderRole(['cargo' => (string)($edit_user['cargo'] ?? '')])) {
                    $defaultPermissionsForEdit['central']['access'] = '0';
                    $defaultPermissionsForEdit['relatorios']['access'] = '0';
                } elseif ((int)$edit_nivel !== 5 && isRequestHrRole(['cargo' => (string)($edit_user['cargo'] ?? '')])) {
                    $defaultPermissionsForEdit['central']['access'] = '1';
                    $defaultPermissionsForEdit['relatorios']['access'] = '1';
                }
                $modulesWithDefaultPermissions = array_unique(array_merge(
                    array_keys(defaultRhModulePermissionsForLevel((int)$edit_nivel)),
                    ['consultar', 'central', 'relatorios', 'admin_users']
                ));
                foreach ($modulesWithDefaultPermissions as $moduleKey) {
                    $existing_permissions[$moduleKey] = array_merge(
                        $defaultRhPermissionsForEdit[$moduleKey] ?? $defaultPermissionsForEdit[$moduleKey] ?? [],
                        $existing_permissions[$moduleKey] ?? []
                    );
                }

                $systemAccessSystems = [];
                $systemAccessMap = null;
                $systemAccessConn = $systemAccessReady ? intranetDatabase() : null;
                if ($systemAccessConn && !$systemAccessConn->connect_error) {
                    $systemAccessConn->set_charset('utf8mb4');
                    $systemAccessMap = loadUserSystemAccessMap($systemAccessConn, (int)$edit_user['id']);
                    $systemResult = $systemAccessConn->query('SELECT id, nome, access_key FROM sistemas_dashboard ORDER BY nome');
                } else {
                    $systemResult = false;
                }
                if ($systemResult) {
                    while ($system = $systemResult->fetch_assoc()) {
                        $systemAccessSystems[] = $system;
                    }
                    $systemResult->free();
                }
                if ($systemAccessConn && !$systemAccessConn->connect_error) {
                    $systemAccessConn->close();
                }
                if ($systemAccessMap === null) {
                    $systemAccessMap = [];
                    $message = 'Não foi possível carregar os acessos aos sistemas.';
                }
            } else {
                $existing_permissions = [];
                $systemAccessSystems = [];
                $systemAccessMap = [];
                $edit_login = '';
                $edit_nome = '';
                $edit_email = '';
                $edit_matricula = '';
                $edit_nivel = 1;
                $edit_departamento_id = '';
                $edit_id_field = 0;
                $edit_ativo = false;
                $edit_funcionario = false;
                $edit_is_admin = false;
            }
            if ($edit_conn && !$edit_conn->connect_error) {
                $edit_conn->close();
            }

            $modules = [
                'horas_extras' => ['label' => '⏰ Horas Extras', 'actions' => ['access' => 'Acessar', 'create' => 'Criar', 'approve' => 'Aprovar', 'cancel' => 'Cancelar']],
                'justificativa' => ['label' => '📋 Justificativa de Ponto', 'actions' => ['access' => 'Acessar', 'create' => 'Criar', 'approve' => 'Aprovar/Rejeitar']],
                'troca_turno' => ['label' => '🔁 Troca de Turno', 'actions' => ['access' => 'Acessar', 'create' => 'Criar', 'approve' => 'Aprovar/Rejeitar']],
                'servico_externo' => ['label' => '🔧 Serviço Externo', 'actions' => ['access' => 'Acessar', 'create' => 'Criar', 'approve' => 'Aprovar/Rejeitar']],
                'consultar' => ['label' => '🔎 Consultar solicitações', 'actions' => ['access' => 'Acessar']],
                'central' => ['label' => '📥 Central de Aprovações', 'actions' => ['access' => 'Ativar']],
                'relatorios' => ['label' => '📊 Relatórios', 'actions' => ['access' => 'Acessar']],
                'admin_users' => ['label' => '🛡 Administração de Usuários', 'actions' => ['access' => 'Acessar']],
            ];

            $total_telas = count($modules);
            $total_perms = 0;
            $granted = 0;
            foreach ($modules as $mk => $m) {
                $total_perms += count($m['actions']);
                foreach ($m['actions'] as $ak => $al) {
                    if (!empty($existing_permissions[$mk][$ak])) $granted++;
                }
            }
            $permissionPercent = $total_perms > 0 ? (int)round(($granted / $total_perms) * 100) : 0;
        ?>
            <?php if ($renderPermissionsModal) { ?>
                <div class="modal-backdrop active" id="permissionsModal" onclick="if (event.target === this) closeModal('permissionsModal')">
                    <div class="modal-panel modal-panel-lg permissions-modal" role="dialog" aria-modal="true" aria-labelledby="permissionsModalTitle" onclick="event.stopPropagation()">
                        <header class="permissions-modal-header">
                            <div class="permissions-modal-heading">
                                <span class="permissions-eyebrow">Administração / Usuários</span>
                                <div class="permissions-title-row">
                                    <div>
                                        <h2 id="permissionsModalTitle">Editar usuário e permissões</h2>
                                        <p>Gerencie dados, acessos e histórico em um só lugar.</p>
                                    </div>
                                    <button type="button" class="modal-close" onclick="closeModal('permissionsModal')" aria-label="Fechar modal">✕</button>
                                </div>
                                <div class="permissions-user-summary">
                                    <span class="permissions-user-avatar"><?php echo e(userInitials($edit_nome ?: $edit_login)); ?></span>
                                    <div class="permissions-user-identity">
                                        <strong><?php echo e($edit_nome ?: $edit_login); ?></strong>
                                        <span>Login: <?php echo e($edit_login ?: '—'); ?> <span aria-hidden="true">·</span> Matrícula: <?php echo e($edit_matricula ?: '—'); ?></span>
                                    </div>
                                    <span id="editUserHeaderStatus" class="permissions-status-badge <?php echo $edit_ativo ? 'is-active' : 'is-inactive'; ?>">
                                        <span aria-hidden="true"></span><span class="edit-user-active-header-label"><?php echo $edit_ativo ? 'Ativo' : 'Inativo'; ?></span>
                                    </span>
                                </div>
                                <div class="permissions-summary" aria-label="Resumo das permissões">
                                    <div class="permissions-summary-item"><strong><?php echo $total_telas; ?></strong><span>Módulos</span></div>
                                    <div class="permissions-summary-item"><strong><?php echo $total_perms; ?></strong><span>Ações possíveis</span></div>
                                    <div class="permissions-summary-item permissions-summary-granted"><strong id="permsGrantedCount"><?php echo $granted; ?></strong><span>Ações concedidas</span></div>
                                    <div class="permissions-summary-progress">
                                        <div><span>Permissões concedidas</span><strong class="permissions-percent"><?php echo $permissionPercent; ?>%</strong></div>
                                        <div class="permissions-progress-track" role="progressbar" aria-label="Percentual de permissões concedidas" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?php echo $permissionPercent; ?>">
                                            <span class="permissions-progress-fill" style="width:<?php echo $permissionPercent; ?>%"></span>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </header>
                        <nav class="permissions-tabs" role="tablist" aria-label="Seções do usuário">
                            <button type="button" class="permissions-tab" id="tab-button-dados" role="tab" aria-controls="tab-dados" aria-selected="true" onclick="showTab('dados')"><span aria-hidden="true">▤</span> Dados</button>
                            <button type="button" class="permissions-tab" id="tab-button-permissoes" role="tab" aria-controls="tab-permissoes" aria-selected="false" onclick="showTab('permissoes')"><span aria-hidden="true">☷</span> Permissões</button>
                            <button type="button" class="permissions-tab" id="tab-button-historico" role="tab" aria-controls="tab-historico" aria-selected="false" onclick="showTab('historico')"><span aria-hidden="true">◷</span> Histórico</button>
                            <?php if ($approvalAssignmentTarget): ?>
                                <button type="button" class="permissions-tab" id="tab-button-aprovacoes" role="tab" aria-controls="tab-aprovacoes" aria-selected="false" onclick="showTab('aprovacoes')"><span aria-hidden="true">✓</span> Aprovações</button>
                            <?php endif; ?>
                        </nav>
                        <div class="permissions-modal-content">
                            <div id="tab-dados" class="permissions-tab-panel" role="tabpanel" aria-labelledby="tab-button-dados" style="display:none;">
                                <form method="post" id="userDataForm">
                                    <input type="hidden" name="action" value="update">
                                    <input type="hidden" name="user_id" value="<?php echo $edit_id_field; ?>">
                                    <input type="hidden" name="csrf_token" value="<?php echo e(getCsrfToken()); ?>">
                                    <section class="edit-user-section">
                                        <div class="edit-user-section-heading">
                                            <span class="edit-user-section-icon" aria-hidden="true">01</span>
                                            <div><h3>Identificação e acesso</h3><p>Dados usados para localizar e acessar a conta.</p></div>
                                        </div>
                                        <div class="edit-user-fields">
                                            <div class="edit-user-field is-readonly">
                                                <label for="editUserLogin">Login</label>
                                                <input id="editUserLogin" type="text" name="login" value="<?php echo e($edit_login); ?>" disabled>
                                                <small>O login não pode ser alterado.</small>
                                            </div>
                                            <div class="edit-user-field">
                                                <label for="editUserName">Nome completo</label>
                                                <input id="editUserName" type="text" name="nome" value="<?php echo e($edit_nome); ?>">
                                            </div>
                                            <div class="edit-user-field">
                                                <label for="editUserMatricula">Matrícula</label>
                                                <input id="editUserMatricula" type="text" name="matricula" value="<?php echo e($edit_matricula); ?>">
                                            </div>
                                            <div class="edit-user-field">
                                                <label for="editUserEmail">E-mail</label>
                                                <input id="editUserEmail" type="email" name="email" value="<?php echo e($edit_email); ?>" required>
                                            </div>
                                        </div>
                                    </section>
                                    <section class="edit-user-section">
                                        <div class="edit-user-section-heading">
                                            <span class="edit-user-section-icon" aria-hidden="true">02</span>
                                            <div><h3>Informações organizacionais</h3><p>Defina o perfil e o departamento associados a esta conta.</p></div>
                                        </div>
                                        <div class="edit-user-fields">
                                            <div class="edit-user-field">
                                                <label for="editUserLevel">Nível de acesso</label>
                                                <select id="editUserLevel" name="nivel">
                                                    <option value="1" <?php echo $edit_nivel == 1 ? ' selected' : ''; ?>>Usuário</option>
                                                    <option value="2" <?php echo $edit_nivel == 2 ? ' selected' : ''; ?>>Funcionário</option>
                                                    <option value="3" <?php echo $edit_nivel == 3 ? ' selected' : ''; ?>>Líder</option>
                                                    <option value="4" <?php echo $edit_nivel == 4 ? ' selected' : ''; ?>>Supervisor</option>
                                                    <option value="5" <?php echo $edit_nivel == 5 ? ' selected' : ''; ?>>Administrador</option>
                                                    <option value="6" <?php echo $edit_nivel == 6 ? ' selected' : ''; ?>>RH</option>
                                                    <option value="7" <?php echo $edit_nivel == 7 ? ' selected' : ''; ?>>Administrativo</option>
                                                </select>
                                            </div>
                                            <div class="edit-user-field">
                                                <label for="editUserDepartment">Departamento</label>
                                                <select id="editUserDepartment" name="departamento_id">
                                                    <option value="">Nenhum</option>
                                                    <?php foreach ($departamentos as $d): ?>
                                                        <option value="<?php echo (int)$d['id']; ?>" <?php echo ((int)$edit_departamento_id === (int)$d['id']) ? ' selected' : ''; ?>><?php echo e($d['nome']); ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </div>
                                            <label class="edit-user-status-toggle">
                                                <input id="editUserActive" type="checkbox" name="ativo" <?php echo $edit_ativo ? ' checked' : ''; ?>>
                                                <span class="edit-user-status-check" aria-hidden="true"></span>
                                                <span><strong>Status da conta</strong><small class="edit-user-active-description"><?php echo $edit_ativo ? 'A conta está ativa.' : 'A conta está inativa.'; ?></small></span>
                                                <span class="permissions-status-badge edit-user-active-badge <?php echo $edit_ativo ? 'is-active' : 'is-inactive'; ?>"><?php echo $edit_ativo ? 'Ativo' : 'Inativo'; ?></span>
                                            </label>
                                        </div>
                                    </section>
                                </form>

                            </div>

                            <div id="tab-permissoes" class="permissions-tab-panel" role="tabpanel" aria-labelledby="tab-button-permissoes">
                                <form method="post" id="permissionsForm">
                                    <input type="hidden" name="action" value="save_permissions">
                                    <input type="hidden" name="user_id" value="<?php echo $edit_id_field; ?>">
                                    <input type="hidden" name="csrf_token" value="<?php echo e(getCsrfToken()); ?>">
                                    <div class="permission-grid">
                                        <?php foreach ($modules as $module_key => $mod): ?>
                                            <?php $existing_for_module = $existing_permissions[$module_key] ?? []; ?>
                                            <?php
                                            $all_checked = true;
                                            foreach ($mod['actions'] as $action_key => $action_label) {
                                                if (empty($existing_for_module[$action_key])) {
                                                    $all_checked = false;
                                                    break;
                                                }
                                            }
                                            ?>
                                            <section class="module-permission-card">
                                                <input type="hidden" name="permissions[<?php echo $module_key; ?>][__present]" value="1">
                                                <div class="module-permission-header">
                                                    <strong><?php echo $mod['label']; ?></strong>
                                                    <label class="module-select-all">
                                                        <input type="checkbox" data-select-all="<?php echo $module_key; ?>" <?php echo $all_checked ? 'checked' : ''; ?> onchange="toggleSelectAll('<?php echo $module_key; ?>', this)">
                                                        <span>Selecionar todas</span>
                                                    </label>
                                                </div>
                                                <div class="module-permission-actions">
                                                    <?php foreach ($mod['actions'] as $action_key => $action_label):
                                                        $checked = !empty($existing_for_module[$action_key]);
                                                    ?>
                                                        <label class="module-permission-action">
                                                            <input class="perm-checkbox" data-module="<?php echo $module_key; ?>" type="checkbox" name="permissions[<?php echo $module_key; ?>][<?php echo $action_key; ?>]" value="1" <?php echo $checked ? 'checked' : ''; ?>>
                                                            <span><?php echo $action_label; ?></span>
                                                        </label>
                                                    <?php endforeach; ?>
                                                </div>
                                            </section>
                                        <?php endforeach; ?>
                                    </div>
                                    <section class="system-access-section">
                                        <div class="system-access-heading">
                                            <div>
                                                <h3>Acesso aos Sistemas</h3>
                                                <p>Controle o acesso deste usuário aos sistemas da empresa.</p>
                                            </div>
                                            <div class="system-access-actions">
                                                <button class="btn btn-secondary" type="button" onclick="setSystemAccessSelection(true)">Selecionar todos</button>
                                                <button class="btn btn-secondary" type="button" onclick="setSystemAccessSelection(false)">Desmarcar todos</button>
                                            </div>
                                        </div>
                                        <?php if (!$systemAccessReady): ?>
                                            <div class="system-access-message">Não foi possível carregar a configuração dos sistemas.</div>
                                        <?php elseif (!$systemAccessSystems): ?>
                                            <div class="system-access-message">Nenhum sistema cadastrado no dashboard.</div>
                                        <?php else: ?>
                                            <div class="system-access-grid">
                                                <?php foreach ($systemAccessSystems as $system): ?>
                                                    <?php
                                                    $systemKey = (string)$system['access_key'];
                                                    $systemAllowed = userCanAccessSystem($systemAccessMap, $systemKey);
                                                    ?>
                                                    <label class="system-access-item <?php echo $systemAllowed ? 'is-allowed' : ''; ?>">
                                                        <input class="system-access-checkbox" type="checkbox" name="system_access[<?php echo e($systemKey); ?>]" value="1" <?php echo $systemAllowed ? 'checked' : ''; ?>>
                                                        <span class="system-access-name"><?php echo e($system['nome']); ?></span>
                                                        <small class="system-access-status <?php echo $systemAllowed ? 'is-allowed' : 'is-blocked'; ?>"><?php echo $systemAllowed ? 'Permitido' : 'Bloqueado'; ?></small>
                                                    </label>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php endif; ?>
                                    </section>
                                </form>
                            </div>

                            <div id="tab-historico" class="permissions-tab-panel" role="tabpanel" aria-labelledby="tab-button-historico" style="display:none;">
                                <section class="history-status-card">
                                    <span class="history-status-icon" aria-hidden="true">◷</span>
                                    <div><span>Status atual</span><strong><?php echo $edit_ativo ? 'Ativo' : 'Inativo'; ?></strong></div>
                                </section>
                                <?php if (!$statusHistoryReady): ?>
                                    <div class="permissions-notice is-warning">Não foi possível carregar o histórico de status.</div>
                                <?php elseif (!$statusHistory): ?>
                                    <div class="permissions-empty-state"><span aria-hidden="true">◷</span><strong>Nenhum histórico disponível</strong><p>Nenhuma alteração de status registrada desde a implantação do histórico.</p></div>
                                <?php else: ?>
                                    <div class="table-wrapper">
                                        <table class="users-table">
                                            <thead><tr><th>Data e hora</th><th>Alteração</th><th>Responsável</th></tr></thead>
                                            <tbody>
                                                <?php foreach ($statusHistory as $statusEvent): ?>
                                                    <?php
                                                    $previousLabel = (int)$statusEvent['status_anterior'] === 1 ? 'Ativo' : 'Inativo';
                                                    $newLabel = (int)$statusEvent['status_novo'] === 1 ? 'Ativo' : 'Inativo';
                                                    ?>
                                                    <tr>
                                                        <td><?php echo e(date('d/m/Y H:i', strtotime((string)$statusEvent['alterado_em']))); ?></td>
                                                        <td><?php echo e($previousLabel . ' → ' . $newLabel); ?></td>
                                                        <td><?php echo e($statusEvent['responsavel_nome']); ?></td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <?php if ($approvalAssignmentTarget): ?>
                                <div id="tab-aprovacoes" class="permissions-tab-panel" role="tabpanel" aria-labelledby="tab-button-aprovacoes" style="display:none;">
                                    <div class="permissions-notice">
                                        <strong>Como funciona</strong>
                                        <p>O nível do usuário não concede nem remove aprovações. Para aprovar, é necessário habilitar a ação <strong>Aprovar</strong> no tipo de solicitação em Permissões e selecionar uma etapa abaixo. A etapa Supervisor também exige um departamento autorizado. O RH pode consultar e acompanhar as solicitações, mas não aprova etapas.</p>
                                    </div>
                                    <?php if (!$approvalDepartmentsReady): ?>
                                        <div class="permissions-notice is-warning">Não foi possível carregar a configuração de etapas e departamentos de aprovação.</div>
                                    <?php else: ?>
                                        <form method="post" id="approvalSettingsForm">
                                            <input type="hidden" name="action" value="save_approval_departments">
                                            <input type="hidden" name="user_id" value="<?php echo $edit_id_field; ?>">
                                            <input type="hidden" name="csrf_token" value="<?php echo e(getCsrfToken()); ?>">
                                            <div class="approval-stage-grid">
                                                <?php
                                                $approvalStageLabels = [
                                                    'supervisor' => ['Supervisor', 'Aprova solicitações do tipo e departamento autorizados. O fluxo específico define se a solicitação será concluída ou seguirá para outra etapa; se houver mais de uma pessoa autorizada, qualquer uma pode aprovar e a primeira decisão válida avança o pedido.'],
                                                    'administrativo' => ['Administrativo', 'Aprova solicitações encaminhadas à etapa Administrativa.'],
                                                ];
                                                ?>
                                                <?php foreach ($approvalStageLabels as $stage => [$stageLabel, $stageDescription]): ?>
                                                    <label class="approval-stage-card">
                                                        <input type="checkbox" name="approval_stages[]" value="<?php echo e($stage); ?>"
                                                            <?php echo in_array($stage, $approvalStages, true) ? 'checked' : ''; ?>>
                                                        <span><strong><?php echo e($stageLabel); ?></strong><small><?php echo e($stageDescription); ?></small></span>
                                                    </label>
                                                <?php endforeach; ?>
                                            </div>
                                            <div class="approval-departments">
                                                <h3>Departamentos da etapa Supervisor</h3>
                                                <p>Selecione as áreas em que o usuário pode atuar como Supervisor. O acesso às consultas do RH e do Administrativo segue as permissões próprias desses perfis.</p>
                                                <div class="approval-department-grid">
                                                <?php foreach ($departamentos as $department): ?>
                                                    <?php $departmentId = (int)$department['id']; ?>
                                                    <label>
                                                        <input type="checkbox" name="departments[]" value="<?php echo $departmentId; ?>"
                                                            <?php echo in_array($departmentId, $approvalDepartmentIds, true) ? 'checked' : ''; ?>>
                                                        <span><?php echo e($department['nome']); ?></span>
                                                    </label>
                                                <?php endforeach; ?>
                                                </div>
                                            </div>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                        <footer class="permissions-modal-footer">
                            <div class="permissions-footer-summary" id="permissionsFooterSummary" hidden>
                                <strong><span id="grantedSummary"><?php echo $granted; ?></span> de <?php echo $total_perms; ?> ações concedidas</strong>
                                <span class="permissions-percent"><?php echo $permissionPercent; ?>%</span>
                            </div>
                            <div class="permissions-footer-actions">
                                <button class="btn btn-secondary" type="button" onclick="closeModal('permissionsModal')">Cancelar</button>
                                <button class="btn btn-primary permissions-modal-submit" type="submit" form="userDataForm" data-tab="dados" hidden>Salvar dados</button>
                                <button class="btn btn-primary permissions-modal-submit" type="submit" form="permissionsForm" data-tab="permissoes" hidden>Salvar permissões</button>
                                <?php if ($approvalAssignmentTarget && $approvalDepartmentsReady): ?>
                                    <button class="btn btn-primary permissions-modal-submit" type="submit" form="approvalSettingsForm" data-tab="aprovacoes" hidden>Salvar configurações de aprovação</button>
                                <?php endif; ?>
                            </div>
                        </footer>
                    </div>
                </div>
            <?php } ?>
        <?php } ?>

        <section class="card user-management-card">
            <div class="section-heading users-section-heading">
                <div class="users-heading-title">
                    <h2>Usuários cadastrados</h2>
                    <span class="results-count" id="resultsCount" aria-live="polite"><?php echo $totalUsuarios; ?> registro<?php echo $totalUsuarios === 1 ? '' : 's'; ?></span>
                </div>
                <div class="view-toggle" aria-label="Modo de visualização">
                    <button type="button" class="active" id="listViewButton" onclick="setUsersView('list')">☷ Lista</button>
                    <button type="button" id="cardsViewButton" onclick="setUsersView('cards')">▦ Cards</button>
                </div>
            </div>

            <div class="users-toolbar">
                <form method="get" id="userFiltersForm" class="users-filter-form">
                    <input type="hidden" name="page" value="<?php echo (int)$page; ?>">
                    <div class="users-toolbar-main">
                        <div class="search-field">
                            <input type="text" id="userSearch" name="search" value="<?php echo htmlspecialchars($searchTerm); ?>" placeholder="Buscar nome, login, e-mail, matrícula ou CPF" autocomplete="off">
                        </div>
                        <details class="secondaryd-filter-menu" <?php echo ($departmentFilter !== '' || $statusFilter !== '' || $levelFilter !== '') ? 'open' : ''; ?>>
                            <summary class="toolbar-control"><span aria-hidden="true">☷</span> Filtros</summary>
                            <div class="secondaryd-filter-popover">
                                <label class="secondaryd-filter-field">
                                    <span>Departamento</span>
                                    <select id="filterDepartment" name="department">
                                        <option value="">Todos os departamentos</option>
                                        <option value="__sem_departamento__" <?php echo $departmentFilter === '__sem_departamento__' ? 'selected' : ''; ?>>Sem departamento</option>
                                        <?php foreach ($departamentos as $d): ?>
                                            <option value="<?php echo htmlspecialchars($d['nome']); ?>" <?php echo $departmentFilter === $d['nome'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($d['nome']); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>
                                <label class="secondaryd-filter-field">
                                    <span>Status</span>
                                    <select id="filterStatus" name="status">
                                        <option value="">Todos os status</option>
                                        <option value="active" <?php echo $statusFilter === 'active' ? 'selected' : ''; ?>>Ativos</option>
                                        <option value="inactive" <?php echo $statusFilter === 'inactive' ? 'selected' : ''; ?>>Inativos</option>
                                    </select>
                                </label>
                                <label class="secondaryd-filter-field">
                                    <span>Perfil</span>
                                    <select id="filterLevel" name="level">
                                        <option value="">Todos os perfis</option>
                                        <?php foreach ([1 => 'Usuário', 2 => 'Funcionário', 3 => 'Líder', 4 => 'Supervisor', 5 => 'Administrador', 6 => 'RH', 7 => 'Administrativo'] as $level => $label): ?>
                                            <option value="<?php echo $level; ?>" <?php echo $levelFilter === (string)$level ? 'selected' : ''; ?>><?php echo $label; ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>
                                <button type="submit" class="btn btn-primary secondaryd-filter-apply">Aplicar filtros</button>
                                <?php if ($searchTerm !== '' || $departmentFilter !== '' || $statusFilter !== '' || $levelFilter !== ''): ?>
                                    <a href="admin_users.php" class="clear-user-filters">Limpar filtros</a>
                                <?php endif; ?>
                            </div>
                        </details>
                        <details class="column-chooser">
                            <summary class="toolbar-control">Colunas</summary>
                            <div class="column-chooser-options" role="group" aria-label="Colunas visíveis na tabela">
                                <label><input type="checkbox" data-column-toggle="user" checked> Usuário</label>
                                <label><input type="checkbox" data-column-toggle="email" checked> E-mail</label>
                                <label><input type="checkbox" data-column-toggle="matricula" checked> Matrícula</label>
                                <?php if ($hasCpfColumn): ?><label><input type="checkbox" data-column-toggle="cpf" checked> CPF</label><?php endif; ?>
                                <?php if ($employeeSourceTablesReady): ?><label><input type="checkbox" data-column-toggle="source" checked> Fonte</label><?php endif; ?>
                                <?php if ($hasEmploymentTypeColumn): ?><label><input type="checkbox" data-column-toggle="employment" checked> Vínculo</label><?php endif; ?>
                                <?php if ($employeeSourceTablesReady): ?><label><input type="checkbox" data-column-toggle="address" checked> Endereço</label><?php endif; ?>
                                <label><input type="checkbox" data-column-toggle="department" checked> Departamento</label>
                                <label><input type="checkbox" data-column-toggle="profile" checked> Perfil</label>
                                <label><input type="checkbox" data-column-toggle="status" checked> Status</label>
                                <label><input type="checkbox" data-column-toggle="actions" checked> Ações</label>
                                <div class="column-chooser-actions">
                                    <button type="button" id="autoFitAllColumns">Ajustar tudo</button>
                                    <button type="button" id="resetColumnLayout">Restaurar padrão</button>
                                </div>
                            </div>
                        </details>
                        <button type="button" class="toolbar-control" id="bulkDepartmentPermissionsButton">Acessos por departamento</button>
                    </div>
                </form>
            </div>

            <form method="post" id="bulkUsersForm">
                <input type="hidden" name="action" value="bulk_status">
                <input type="hidden" name="csrf_token" value="<?php echo e(getCsrfToken()); ?>">
                <div class="bulk-toolbar" id="bulkToolbar" hidden>
                    <strong><span id="selectedUsersCount">0</span> usuários selecionados</strong>
                    <button type="submit" name="bulk_status" value="active">Ativar</button>
                    <button type="submit" name="bulk_status" value="inactive">Desativar</button>
                    <button type="button" id="bulkPermissionsButton">Liberar permissões em massa</button>
                </div>
            <div class="table-wrapper users-grid list-view" id="usersGrid">
                <table class="users-table">
                    <thead>
                        <tr>
                            <th><input type="checkbox" id="selectVisibleUsers" aria-label="Selecionar usuários visíveis"></th>
                            <th data-column-id="user">Usuário</th>
                            <th data-column-id="email">E-mail</th>
                            <th data-column-id="matricula">Matrícula</th>
                            <?php if ($hasCpfColumn): ?><th data-column-id="cpf">CPF</th><?php endif; ?>
                            <?php if ($employeeSourceTablesReady): ?><th data-column-id="source">Fonte</th><?php endif; ?>
                            <?php if ($hasEmploymentTypeColumn): ?><th data-column-id="employment">Vínculo</th><?php endif; ?>
                            <?php if ($employeeSourceTablesReady): ?><th data-column-id="address">Endereço</th><?php endif; ?>
                            <th data-column-id="department">Departamento</th>
                            <th data-column-id="profile">Perfil</th>
                            <th data-column-id="status">Status</th>
                            <th data-column-id="actions">Ações</th>
                        </tr>
                    </thead>
                    <tbody>
                <?php foreach ($usuarios as $u): ?>
                    <?php
                    $userLevel = (int)($u['nivel'] ?? 1);
                    $userSource = (string)($u['fontes_cadastro'] ?? '');
                    $sourceBadgeClass = stripos($userSource, 'Complementar') !== false
                        ? 'source-badge source-secondary'
                        : 'source-badge';
                    ?>
                    <tr class="user-row"
                        data-name="<?php echo htmlspecialchars(strtolower($u['nome'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                        data-login="<?php echo htmlspecialchars(strtolower($u['login'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                        data-email="<?php echo htmlspecialchars(strtolower($u['email'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                        data-matricula="<?php echo htmlspecialchars(strtolower($u['matricula'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                        data-level="<?php echo (int)($u['nivel'] ?? 1); ?>"
                        data-department="<?php echo htmlspecialchars(strtolower($u['departamento_nome'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                        data-status="<?php echo ((int)($u['ativo'] ?? 0) === 1) ? 'active' : 'inactive'; ?>">
                        <td><input type="checkbox" class="user-select" name="selected_users[]" value="<?php echo (int)$u['id']; ?>" aria-label="Selecionar <?php echo htmlspecialchars($u['nome'] ?? 'usuário'); ?>"></td>
                        <td data-column-id="user"><div class="user-cell">
                            <div class="user-avatar">
                                <?php echo htmlspecialchars(userInitials($u['nome'] ?? $u['login'] ?? 'U')); ?>
                            </div>
                            <div><strong><?php echo htmlspecialchars($u['nome'] ?? ''); ?></strong><small>@<?php echo htmlspecialchars($u['login'] ?? ''); ?></small></div>
                        </div></td>
                        <td data-column-id="email"><?php echo e($u['email'] ?? ''); ?></td>
                        <td data-column-id="matricula"><?php echo e(!empty($u['matricula']) ? $u['matricula'] : '—'); ?></td>
                        <?php if ($hasCpfColumn): ?><td data-column-id="cpf" class="cpf-cell"><?php echo e(!empty($u['cpf']) ? $u['cpf'] : '—'); ?></td><?php endif; ?>
                        <?php if ($employeeSourceTablesReady): ?><td data-column-id="source"><?php if ($userSource !== ''): ?><span class="<?php echo $sourceBadgeClass; ?>"><?php echo e($userSource); ?></span><?php else: ?><span class="table-secondary">—</span><?php endif; ?></td><?php endif; ?>
                        <?php if ($hasEmploymentTypeColumn): ?>
                            <td data-column-id="employment"><?php if (!empty($u['vinculo_empregaticio'])): ?><span class="employment-badge"><?php echo e($u['vinculo_empregaticio']); ?></span><?php else: ?><span class="table-secondary">—</span><?php endif; ?></td>
                        <?php endif; ?>
                        <?php if ($employeeSourceTablesReady): ?><td data-column-id="address" class="user-address" title="<?php echo e($u['endereco'] ?? ''); ?>"><?php echo e(!empty($u['endereco']) ? $u['endereco'] : '—'); ?></td><?php endif; ?>
                        <td data-column-id="department"><span class="department-badge"><?php echo e($u['departamento_nome'] ?? 'Sem departamento'); ?></span></td>
                        <td data-column-id="profile"><span class="badge badge-level profile-level-<?php echo $userLevel; ?>"><?php echo e(getNivelNomeLocal($userLevel)); ?></span></td>
                        <td data-column-id="status"><span class="status-pill <?php echo ((int)($u['ativo'] ?? 0) === 1) ? 'active' : 'inactive'; ?>"<?php echo ((int)($u['ativo'] ?? 0) === 1) ? '' : ' aria-label="Inativo" title="Inativo"'; ?>><?php echo ((int)($u['ativo'] ?? 0) === 1) ? 'Ativo' : '⚠'; ?></span></td>
                        <td data-column-id="actions"><div class="table-actions-inline"><a href="?<?php echo e($userListQuery); ?>&amp;edit_permissions=<?php echo (int)$u['id']; ?>" class="chip">⚙️ Editar</a>
                                <?php if ((int)($u['id'] ?? 0) !== $current_user_id): ?>
                                    <details class="action-menu">
                                        <summary aria-label="Mais ações">⋮</summary>
                                        <div class="action-menu-panel">
                                            <a href="?<?php echo e($userListQuery); ?>&amp;edit_permissions=<?php echo (int)$u['id']; ?>">✏️ Editar usuário</a>
                                            <a href="?<?php echo e($userListQuery); ?>&amp;edit_permissions=<?php echo (int)$u['id']; ?>#tab-permissoes">🔑 Permissões</a>
                                            <a href="#bulkUsersForm" onclick="document.querySelector('.user-select[value=\'<?php echo (int)$u['id']; ?>\']').checked=true; updateBulkSelection();">⏸ Selecionar para status</a>
                                        </div>
                                    </details>
                                <?php endif; ?>
                        </div></td>
                    </tr>
                <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="table-wrapper cards-view" id="usersCards">
                <?php foreach ($usuarios as $u): ?>
                    <article class="user-card user-row" data-status="<?php echo ((int)($u['ativo'] ?? 0) === 1) ? 'active' : 'inactive'; ?>">
                        <div class="user-card-header">
                            <input type="checkbox" class="user-select" name="selected_users[]" value="<?php echo (int)$u['id']; ?>" aria-label="Selecionar <?php echo e($u['nome'] ?? 'usuário'); ?>">
                            <div class="user-avatar"><?php echo e(userInitials($u['nome'] ?? $u['login'] ?? 'U')); ?></div>
                            <div class="user-title"><span class="user-name"><?php echo e($u['nome'] ?? ''); ?></span><span class="user-login">@<?php echo e($u['login'] ?? ''); ?></span></div>
                        </div>
                        <div class="user-meta"><span><?php echo e($u['departamento_nome'] ?? 'Sem departamento'); ?></span><span><?php echo e($u['email'] ?? ''); ?></span><?php if (!empty($u['fontes_cadastro'])): ?><span>Fonte: <?php echo e($u['fontes_cadastro']); ?></span><?php endif; ?><?php if (!empty($u['vinculo_empregaticio'])): ?><span>Vínculo: <?php echo e($u['vinculo_empregaticio']); ?></span><?php endif; ?><?php if (!empty($u['endereco'])): ?><span>Endereço: <?php echo e($u['endereco']); ?></span><?php endif; ?></div>
                        <div class="user-badges"><span class="badge badge-level"><?php echo e(getNivelNomeLocal($u['nivel'])); ?></span><span class="status-pill <?php echo ((int)($u['ativo'] ?? 0) === 1) ? 'active' : 'inactive'; ?>"<?php echo ((int)($u['ativo'] ?? 0) === 1) ? '' : ' aria-label="Inativo" title="Inativo"'; ?>><?php echo ((int)($u['ativo'] ?? 0) === 1) ? 'Ativo' : '⚠'; ?></span></div>
                        <div class="user-actions"><small class="table-secondary">Matrícula: <?php echo e(!empty($u['matricula']) ? $u['matricula'] : '—'); ?></small><details class="action-menu"><summary aria-label="Mais ações">⋮</summary><div class="action-menu-panel"><a href="?<?php echo e($userListQuery); ?>&amp;edit_permissions=<?php echo (int)$u['id']; ?>">✏️ Editar usuário</a><a href="?<?php echo e($userListQuery); ?>&amp;edit_permissions=<?php echo (int)$u['id']; ?>#tab-permissoes">🔑 Permissões</a></div></details></div>
                    </article>
                <?php endforeach; ?>
            </div>
            </form>

            <div class="modal-backdrop" id="bulkPermissionsModal" onclick="if (event.target === this) closeBulkPermissionsModal()">
                <div class="modal-panel bulk-permissions-modal" role="dialog" aria-modal="true" aria-labelledby="bulkPermissionsTitle" onclick="event.stopPropagation()">
                    <div class="modal-header">
                        <div>
                            <span class="modal-eyebrow">Permissões em massa</span>
                            <h2 id="bulkPermissionsTitle">Liberar acessos aos sistemas</h2>
                        </div>
                        <button type="button" class="modal-close" onclick="closeBulkPermissionsModal()" aria-label="Fechar">✕</button>
                    </div>
                    <div class="bulk-permissions-body">
                        <label class="bulk-permissions-scope">
                            <span>Aplicar para</span>
                            <select id="bulkPermissionScope">
                                <option value="selected">Colaboradores selecionados</option>
                                <option value="department">Todos os ativos de um departamento</option>
                            </select>
                        </label>
                        <section id="bulkPermissionUsersSection">
                            <h3>Colaboradores selecionados</h3>
                            <div id="bulkPermissionsUsers" class="bulk-permissions-users"></div>
                        </section>
                        <section id="bulkPermissionDepartmentSection" hidden>
                            <h3>Departamento</h3>
                            <select id="bulkPermissionDepartment">
                                <option value="">Selecione um departamento</option>
                                <?php foreach ($departamentos as $department): ?>
                                    <option value="<?php echo (int)$department['id']; ?>"><?php echo e($department['nome']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </section>
                        <section>
                            <h3>Sistemas</h3>
                            <div class="bulk-permissions-systems">
                                <?php foreach ($bulkSystemSystems as $system): ?>
                                    <label>
                                        <input type="checkbox" name="bulk_system_keys[]" value="<?php echo e($system['access_key']); ?>">
                                        <span><?php echo e($system['nome']); ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </section>
                        <section class="bulk-permissions-summary">
                            <strong>Resumo</strong>
                            <div id="bulkPermissionsSummary">Selecione sistemas para aplicar.</div>
                        </section>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" onclick="closeBulkPermissionsModal()">Cancelar</button>
                        <button type="button" class="btn btn-primary" id="bulkPermissionsApply">Aplicar permissões</button>
                    </div>
                </div>
            </div>

            <div class="pagination" aria-label="Paginação de usuários">
                <?php for ($pageNumber = 1; $pageNumber <= $totalPages; $pageNumber++): ?>
                    <?php
                    $paginationParams = http_build_query([
                        'page' => $pageNumber,
                        'search' => $searchTerm,
                        'department' => $departmentFilter,
                        'status' => $statusFilter,
                        'level' => $levelFilter,
                    ]);
                    ?>
                    <a href="?<?php echo htmlspecialchars($paginationParams); ?>" class="<?php echo $pageNumber === $page ? 'active' : ''; ?>"><?php echo $pageNumber; ?></a>
                <?php endfor; ?>
            </div>

            <div class="empty-state" id="emptyState" style="display:none;">Nenhum usuário encontrado com esses filtros.</div>
        </section>

        <div class="modal-backdrop<?php echo isset($_GET['abrir_pendencias']) && $_GET['abrir_pendencias'] === '1' ? ' active' : ''; ?>" id="validationModal" onclick="if (event.target === this) closeModal('validationModal')">
            <div class="modal-panel modal-panel-lg" onclick="event.stopPropagation()">
                <div class="modal-header">
                    <div><h3>Pendentes de validação (<?php echo $validationCount; ?>)</h3><div class="muted">As duas fontes de funcionários são consultadas separadamente. A planilha complementar (XLSX) é identificada como temporária; novas contas só são criadas após a aprovação. Confirme departamento e setor.</div></div>
                    <button type="button" class="modal-close" onclick="closeModal('validationModal')">✕</button>
                </div>
                <div class="modal-body">
                    <?php if (!$validationPending): ?>
                        <div class="muted">Nenhuma pendência encontrada. Use “Detectar novos” para conferir os arquivos das fontes configuradas.</div>
                    <?php else: ?>
                        <form method="post" id="validationForm" onsubmit="return confirmValidationApproval(event)">
                            <input type="hidden" name="csrf_token" value="<?php echo e(getCsrfToken()); ?>">
                            <input type="hidden" name="action" value="approve_validation">
                            <div class="page-actions" style="margin-bottom:12px">
                                <button type="button" class="btn btn-secondary" onclick="setValidationSelection(true)">Selecionar todos</button>
                                <button type="button" class="btn btn-secondary" onclick="setValidationSelection(false)">Desmarcar todos</button>
                                <button type="submit" class="btn btn-primary">Aprovar selecionados</button>
                                <button type="submit" class="btn btn-secondary" formaction="admin_users.php" name="action" value="reject_validation" onclick="return confirm('Rejeitar os registros selecionados?')">Rejeitar selecionados</button>
                            </div>
                            <div class="validation-list">
                                <?php foreach ($validationPending as $pending): ?>
                                    <?php $pendingId = (int)$pending['id']; ?>
                                    <?php
                                    $suggestedDepartmentId = 0;
                                    $pendingCpf = preg_replace('/\D+/', '', (string)($pending['cpf_exibicao'] ?? $pending['rh_cpf'] ?? '')) ?? '';
                                    foreach ($departamentos as $departmentOption) {
                                        if (normalizeTextKey($departmentOption['nome'] ?? '') === normalizeTextKey($pending['departamento_sugerido'] ?? '')) {
                                            $suggestedDepartmentId = (int)$departmentOption['id'];
                                            break;
                                        }
                                    }
                                    ?>
                                    <article class="validation-row <?php echo $pending['status_validacao'] === 'REVISAR' ? 'review' : ''; ?>">
                                        <div class="validation-person">
                                            <input type="checkbox" class="validation-select" name="validation_ids[]" value="<?php echo $pendingId; ?>" aria-label="Selecionar <?php echo e($pending['nome']); ?>">
                                            <div class="validation-person-details">
                                                <strong><?php echo e($pending['nome']); ?></strong>
                                                <div class="validation-meta">
                                                    <span>Matrícula: <?php echo e($pending['matricula'] ?: '—'); ?></span>
                                                    <span>CPF: <?php echo e($pending['cpf_exibicao'] ?: '—'); ?></span>
                                                    <?php if (!empty($pending['rh_endereco'])): ?><span>Endereço: <?php echo e($pending['rh_endereco']); ?></span><?php endif; ?>
                                                    <span><?php echo e($pending['tipo_pendencia']); ?> · Detectado em <?php echo e(date('d/m/Y H:i', strtotime($pending['data_deteccao']))); ?></span>
                                                </div>
                                            </div>
                                            <div class="validation-badges">
                                                <span class="badge"><?php echo (int)($pending['rh_fonte_id'] ?? 0) === EMPLOYEE_SOURCE_SECONDARY || str_starts_with((string)$pending['origem'], 'Complementar | ') ? 'Temporário · Fonte complementar' : 'Fonte principal'; ?></span>
                                                <span class="badge"><?php echo e($pending['status_validacao']); ?></span>
                                            </div>
                                        </div>
                                        <?php if (strlen($pendingCpf) !== 11): ?>
                                            <div class="validation-warning" role="note">
                                                Atenção: CPF ausente ou inválido na fonte RH. Novos cadastros não podem ser criados sem CPF; confira ou corrija essa informação na origem.
                                            </div>
                                        <?php endif; ?>
                                        <div class="validation-fields">
                                            <label>Cargo<input type="text" name="cargo_<?php echo $pendingId; ?>" value="<?php echo e($pending['cargo_sugerido'] ?: $pending['usuario_cargo']); ?>"></label>
                                            <label>Setor<input type="text" name="setor_<?php echo $pendingId; ?>" value="<?php echo e($pending['setor']); ?>"></label>
                                            <label>Departamento
                                                <input type="hidden" name="department_<?php echo $pendingId; ?>" value="<?php echo $suggestedDepartmentId; ?>">
                                                <select aria-label="Departamento de <?php echo e($pending['nome']); ?>" onchange="this.previousElementSibling.value=this.value">
                                                    <option value="">Selecione o departamento</option>
                                                    <?php foreach ($departamentos as $department): ?>
                                                        <option value="<?php echo (int)$department['id']; ?>" <?php echo (int)$department['id'] === $suggestedDepartmentId ? 'selected' : ''; ?>><?php echo e($department['nome']); ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </label>
                                        </div>
                                        <div class="validation-origin">
                                            <strong>Origem: <?php echo e($pending['origem'] ?: '—'); ?></strong>
                                            <?php if (!empty($pending['regra_classificacao'])): ?><span class="muted"><?php echo e($pending['regra_classificacao']); ?></span><?php endif; ?>
                                        </div>
                                    </article>
                                <?php endforeach; ?>
                            </div>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="modal-backdrop<?php echo in_array(($action ?? ''), ['resolve_offboarding', 'resolve_offboarding_bulk'], true) ? ' active' : ''; ?>" id="offboardingModal" onclick="if (event.target === this) closeModal('offboardingModal')">
            <div class="modal-panel modal-panel-lg" role="dialog" aria-modal="true" aria-labelledby="offboardingModalTitle" onclick="event.stopPropagation()">
                <div class="modal-header">
                    <div>
                        <h3 id="offboardingModalTitle">Revisão de desligamentos (<?php echo count($offboardingPending); ?>)</h3>
                        <div class="muted">Confira o motivo e os arquivos consultados antes de confirmar o desligamento ou manter o funcionário ativo.</div>
                    </div>
                    <button type="button" class="modal-close" aria-label="Fechar" onclick="closeModal('offboardingModal')">✕</button>
                </div>
                <div class="modal-body">
                    <?php if ($offboardingPending === []): ?>
                        <div class="muted">Nenhum funcionário aguarda revisão.</div>
                    <?php else: ?>
                        <form method="post" id="offboardingBulkForm" onsubmit="return confirmOffboardingBulk(event)">
                            <input type="hidden" name="csrf_token" value="<?php echo e(getCsrfToken()); ?>">
                            <input type="hidden" name="action" value="resolve_offboarding_bulk">
                            <div class="page-actions" style="margin-bottom:12px">
                                <button type="button" class="btn btn-secondary" onclick="setOffboardingSelection(true)">Selecionar todos</button>
                                <button type="button" class="btn btn-secondary" onclick="setOffboardingSelection(false)">Desmarcar todos</button>
                                <button type="submit" class="btn btn-danger" id="bulkOffboardingSubmit" <?php echo $statusHistoryReady ? '' : 'disabled'; ?>>
                                    Inativar selecionados (<span id="selectedOffboardingCount">0</span>)
                                </button>
                            </div>
                        </form>
                        <div class="table-wrapper">
                            <table>
                                <thead>
                                    <tr>
                                        <th><input type="checkbox" id="selectAllOffboarding" aria-label="Selecionar todos os desligamentos pendentes" onchange="setOffboardingSelection(this.checked)"></th>
                                        <th>Funcionário</th>
                                        <th>Matrícula / CPF</th>
                                        <th>Motivo / arquivos comparados</th>
                                        <th>Varredura</th>
                                        <th>Revisão manual</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($offboardingPending as $offboardingRow): ?>
                                        <tr>
                                            <td><input type="checkbox" class="offboarding-select" value="<?php echo (int)$offboardingRow['id']; ?>" aria-label="Selecionar <?php echo e($offboardingRow['nome'] ?? 'funcionário'); ?>"></td>
                                            <td>
                                                <strong><?php echo e($offboardingRow['nome'] ?? ''); ?></strong>
                                                <small>@<?php echo e($offboardingRow['login'] ?? ''); ?></small>
                                            </td>
                                            <td><?php echo e($offboardingRow['matricula'] ?: '—'); ?> / <?php echo e($offboardingRow['cpf'] ?: '—'); ?></td>
                                            <td>
                                                <strong><?php echo e($offboardingRow['motivo'] ?? ''); ?></strong><br>
                                                Fonte principal: <?php echo e($offboardingRow['primary_file']); ?><br>
                                                Fonte complementar: <?php echo e($offboardingRow['secondary_file']); ?><br>
                                                <small>Principal <?php echo e(date('d/m/Y H:i', strtotime($offboardingRow['primary_modified']))); ?> · Complementar <?php echo e(date('d/m/Y H:i', strtotime($offboardingRow['secondary_modified']))); ?></small>
                                            </td>
                                            <td><?php echo e(date('d/m/Y H:i', strtotime($offboardingRow['ultima_varredura']))); ?></td>
                                            <td>
                                                <form method="post" class="offboarding-review-actions">
                                                    <input type="hidden" name="csrf_token" value="<?php echo e(getCsrfToken()); ?>">
                                                    <input type="hidden" name="action" value="resolve_offboarding">
                                                    <input type="hidden" name="offboarding_id" value="<?php echo (int)$offboardingRow['id']; ?>">
                                                    <button type="submit" name="resolution" value="deactivate" class="btn btn-danger" onclick="return confirm('Confirma que este funcionário foi desligado? A conta será desativada e o histórico registrado.');" <?php echo $statusHistoryReady ? '' : 'disabled'; ?>>Confirmar desligamento</button>
                                                    <button type="submit" name="resolution" value="keep" class="btn btn-secondary" formnovalidate>Manter ativo</button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="modal-backdrop" id="offboardingBulkConfirmModal" onclick="if (event.target === this) closeModal('offboardingBulkConfirmModal')">
            <div class="modal-panel" role="dialog" aria-modal="true" aria-labelledby="offboardingBulkConfirmTitle" onclick="event.stopPropagation()">
                <div class="modal-header">
                    <h3 id="offboardingBulkConfirmTitle">Confirmar inativação em massa</h3>
                    <button type="button" class="modal-close" aria-label="Cancelar" onclick="closeModal('offboardingBulkConfirmModal')">✕</button>
                </div>
                <div class="modal-body">
                    <p>Você está prestes a inativar <strong id="offboardingBulkConfirmCount">0</strong> conta(s) selecionada(s).</p>
                    <p class="muted">Essa ação será registrada no histórico de cada funcionário.</p>
                    <div class="offboarding-confirm-actions">
                        <button type="button" class="btn btn-secondary" onclick="closeModal('offboardingBulkConfirmModal')">Cancelar</button>
                        <button type="button" class="btn btn-danger" id="confirmOffboardingBulkButton" onclick="submitOffboardingBulk()">Confirmar inativação</button>
                    </div>
                </div>
            </div>
        </div>

        <div class="modal-backdrop<?php echo $validationScanCompleted ? ' active' : ''; ?>" id="validationScanResultModal" onclick="if (event.target === this) closeModal('validationScanResultModal')">
            <div class="modal-panel" role="dialog" aria-modal="true" aria-labelledby="validationScanResultTitle" onclick="event.stopPropagation()">
                <div class="modal-header">
                    <div class="validation-scan-heading">
                        <span class="validation-scan-success-icon" aria-hidden="true">✓</span>
                        <div>
                            <h3 id="validationScanResultTitle">Verificação concluída</h3>
                            <p><?php echo !empty($validationScanSummary['reference_mode']) ? 'Verificação com registros locais de referência; nenhuma conta existente foi alterada.' : 'Resumo da leitura e sincronização das fontes de funcionários.'; ?></p>
                        </div>
                    </div>
                    <button type="button" class="modal-close" aria-label="Fechar" onclick="closeModal('validationScanResultModal')">✕</button>
                </div>
                <div class="modal-body">
                    <?php if ($validationScanCompleted && $validationScanSummary !== []): ?>
                        <section class="validation-scan-section" aria-labelledby="validationScanOverviewTitle">
                            <h4 id="validationScanOverviewTitle">Visão geral</h4>
                            <div class="validation-scan-metrics">
                                <div class="validation-scan-metric" data-tone="blue"><span class="validation-scan-metric-value"><?php echo e((string)$validationScanSummary['matched']); ?></span><span class="validation-scan-metric-label">Funcionários já cadastrados</span></div>
                                <div class="validation-scan-metric" data-tone="<?php echo $validationScanSummary['created'] > 0 ? 'green' : 'blue'; ?>"><span class="validation-scan-metric-value"><?php echo e((string)$validationScanSummary['created']); ?></span><span class="validation-scan-metric-label">Novos registros identificados</span></div>
                                <div class="validation-scan-metric" data-tone="<?php echo $validationScanSummary['pending'] === null ? 'blue' : ($validationScanSummary['pending'] > 0 ? 'amber' : 'green'); ?>"><span class="validation-scan-metric-value"><?php echo $validationScanSummary['pending'] === null ? '—' : e((string)$validationScanSummary['pending']); ?></span><span class="validation-scan-metric-label"><?php echo $validationScanSummary['pending'] === null ? 'Fila atual não consultada' : 'Pendências aguardando conferência'; ?></span></div>
                                <div class="validation-scan-metric" data-tone="<?php echo $validationScanSummary['refreshed'] > 0 ? 'green' : 'blue'; ?>"><span class="validation-scan-metric-value"><?php echo e((string)$validationScanSummary['refreshed']); ?></span><span class="validation-scan-metric-label">Pendências atualizadas</span></div>
                            </div>
                        </section>

                        <section class="validation-scan-section" aria-labelledby="validationScanSourcesTitle">
                            <h4 id="validationScanSourcesTitle">Fontes consultadas</h4>
                            <div class="validation-scan-source">
                                <div class="validation-scan-source-header">
                                    <strong>Fonte principal</strong>
                                    <span><?php echo !empty($validationScanSummary['reference_mode']) ? 'Registros locais de referência; sem consulta a arquivos externos' : ($validationScanSummary['uploaded_secondary'] ? 'Não consultada nesta verificação' : 'Arquivo principal e lista de desligados'); ?></span>
                                </div>
                                <?php if (!$validationScanSummary['uploaded_secondary']): ?>
                                    <div class="validation-scan-metrics">
                                        <div class="validation-scan-metric" data-tone="blue"><span class="validation-scan-metric-value"><?php echo e((string)$validationScanSummary['principal_count']); ?></span><span class="validation-scan-metric-label">Registros consultados</span></div>
                                        <div class="validation-scan-metric" data-tone="<?php echo $validationScanSummary['principal_matriculas_atualizadas'] > 0 ? 'green' : 'blue'; ?>"><span class="validation-scan-metric-value"><?php echo e((string)$validationScanSummary['principal_matriculas_atualizadas']); ?></span><span class="validation-scan-metric-label">Matrículas principais atualizadas</span></div>
                                        <div class="validation-scan-metric" data-tone="<?php echo $validationScanSummary['automatic_deactivations'] > 0 ? 'amber' : 'blue'; ?>"><span class="validation-scan-metric-value"><?php echo e((string)$validationScanSummary['automatic_deactivations']); ?></span><span class="validation-scan-metric-label">Contas inativadas pela lista de desligados</span></div>
                                    </div>
                                <?php else: ?>
                                    <p class="validation-scan-source-header"><span>O envio somente da planilha complementar não executa a revisão de desligamentos.</span></p>
                                <?php endif; ?>
                            </div>
                            <div class="validation-scan-source">
                                <div class="validation-scan-source-header">
                                    <strong>Fonte complementar</strong>
                                    <span><?php echo e($validationScanSummary['secondary_filename']); ?></span>
                                </div>
                                <div class="validation-scan-metrics">
                                    <div class="validation-scan-metric" data-tone="blue"><span class="validation-scan-metric-value"><?php echo e((string)$validationScanSummary['secondary_count']); ?></span><span class="validation-scan-metric-label">Temporários identificados</span></div>
                                    <div class="validation-scan-metric" data-tone="blue"><span class="validation-scan-metric-value"><?php echo e((string)$validationScanSummary['secondary_rows']); ?></span><span class="validation-scan-metric-label">Linhas com dados</span></div>
                                    <div class="validation-scan-metric" data-tone="green"><span class="validation-scan-metric-value"><?php echo e((string)$validationScanSummary['secondary_valid']); ?></span><span class="validation-scan-metric-label">Registros válidos</span></div>
                                    <div class="validation-scan-metric" data-tone="<?php echo $validationScanSummary['secondary_skipped'] > 0 ? 'amber' : 'blue'; ?>"><span class="validation-scan-metric-value"><?php echo e((string)$validationScanSummary['secondary_skipped']); ?></span><span class="validation-scan-metric-label">Ignorados por dados ausentes ou inválidos</span></div>
                                </div>
                            </div>
                        </section>

                        <section class="validation-scan-section" aria-labelledby="validationScanReviewTitle">
                            <h4 id="validationScanReviewTitle">Processamento e revisão</h4>
                            <div class="validation-scan-metrics">
                                <div class="validation-scan-metric" data-tone="<?php echo $validationScanSummary['uploaded_secondary'] || !empty($validationScanSummary['reference_mode']) ? 'blue' : ($validationScanSummary['offboarding_queued'] > 0 ? 'amber' : 'blue'); ?>"><span class="validation-scan-metric-value"><?php echo $validationScanSummary['uploaded_secondary'] || !empty($validationScanSummary['reference_mode']) ? '—' : e((string)$validationScanSummary['offboarding_queued']); ?></span><span class="validation-scan-metric-label"><?php echo !empty($validationScanSummary['reference_mode']) ? 'Revisão desativada com dados de referência' : ($validationScanSummary['uploaded_secondary'] ? 'Revisão de desligamentos não executada' : 'Incluídos para revisão manual'); ?></span></div>
                                <div class="validation-scan-metric" data-tone="<?php echo $validationScanSummary['offboarding_pending'] === null ? 'blue' : ($validationScanSummary['offboarding_pending'] > 0 ? 'amber' : 'green'); ?>"><span class="validation-scan-metric-value"><?php echo $validationScanSummary['offboarding_pending'] === null ? '—' : e((string)$validationScanSummary['offboarding_pending']); ?></span><span class="validation-scan-metric-label"><?php echo !empty($validationScanSummary['reference_mode']) ? 'Fonte de desligamentos não configurada' : 'Pendências de desligamento aguardando revisão'; ?></span></div>
                                <div class="validation-scan-metric" data-tone="blue"><span class="validation-scan-metric-value"><?php echo e((string)$validationScanSummary['already_resolved']); ?></span><span class="validation-scan-metric-label">Validações anteriormente concluídas</span></div>
                                <div class="validation-scan-metric" data-tone="<?php echo $validationScanSummary['source_conflicts'] > 0 ? 'amber' : 'blue'; ?>"><span class="validation-scan-metric-value"><?php echo e((string)$validationScanSummary['source_conflicts']); ?></span><span class="validation-scan-metric-label">Conflitos de identificadores/origem</span></div>
                                <div class="validation-scan-metric" data-tone="<?php echo $validationScanSummary['principal_preferred_duplicates'] > 0 ? 'green' : 'blue'; ?>"><span class="validation-scan-metric-value"><?php echo e((string)$validationScanSummary['principal_preferred_duplicates']); ?></span><span class="validation-scan-metric-label">Duplicidades resolvidas em favor da fonte principal</span></div>
                            </div>
                        </section>

                        <div class="validation-scan-final">
                            <span class="validation-scan-final-icon" aria-hidden="true">✓</span>
                            <div>
                                <strong>Processamento finalizado</strong>
                                <p><?php echo !empty($validationScanSummary['reference_mode']) ? 'Nenhuma conta foi criada ou alterada. ' : 'Nenhuma conta foi criada. '; ?><?php echo $validationScanSummary['pending'] === null ? 'O total da fila de conferência não pôde ser consultado.' : ($validationScanSummary['pending'] === 0 ? 'Nenhuma pendência permanece aguardando conferência.' : 'Há pendências aguardando conferência na fila.'); ?><?php echo $validationScanSummary['secondary_skipped'] === 0 && $validationScanSummary['source_conflicts'] === 0 ? ' Nenhuma inconsistência foi identificada nos registros processados.' : ' Há registros que exigem atenção nos indicadores acima.' ?></p>
                            </div>
                        </div>
                    <?php else: ?>
                        <p><?php echo e($message); ?></p>
                    <?php endif; ?>
                    <div class="validation-scan-result-actions">
                        <button type="button" class="btn btn-primary" onclick="closeModal('validationScanResultModal')">Fechar</button>
                    </div>
                </div>
            </div>
        </div>

        <div class="modal-backdrop" id="createUserModal" onclick="if (event.target === this) closeModal('createUserModal')">
            <div class="modal-panel" onclick="event.stopPropagation()">
                <div class="modal-header">
                    <div>
                        <h3 style="margin:0;">Criar novo usuário</h3>
                        <p class="muted" style="margin-top:4px;">Cadastre a conta sem carregar a página inteira.</p>
                    </div>
                    <button type="button" class="modal-close" onclick="closeModal('createUserModal')">✕</button>
                </div>
                <div class="modal-body">
                    <form method="post">
                        <input type="hidden" name="action" value="create">
                        <input type="hidden" name="csrf_token" value="<?php echo e(getCsrfToken()); ?>">
                        <div class="form-grid">
                            <div>
                                <label>Login</label>
                                <input type="text" name="login" required>
                            </div>
                            <div>
                                <label>Nome</label>
                                <input type="text" name="nome" required>
                            </div>
                            <div>
                                <label>Matrícula</label>
                                <input type="text" name="matricula">
                            </div>
                            <div>
                                <label>Email</label>
                                <input type="email" name="email" required>
                            </div>
                            <div>
                                <label>Senha</label>
                                <input type="password" name="senha" required>
                            </div>
                            <div>
                                <label>Nível</label>
                                <select id="createNivel" name="nivel" onchange="syncCreateAdminState()">
                                    <option value="1">Usuário</option>
                                    <option value="2">Funcionário</option>
                                    <option value="3">Líder</option>
                                    <option value="4">Supervisor</option>
                                    <option value="5">Administrador</option>
                                    <option value="6">RH</option>
                                    <option value="7">Administrativo</option>
                                </select>
                                <div class="toggle-row">
                                    <label class="inline-toggle"><input type="checkbox" id="createIsAdmin" name="is_admin" value="1" onchange="syncCreateAdminState()"> Administrador</label>
                                    <label class="inline-toggle"><input type="checkbox" name="ativo" checked> Ativo</label>
                                    <label class="inline-toggle"><input type="checkbox" name="funcionario" value="1"> Funcionário</label>
                                </div>
                                <label>Departamento (opcional)</label>
                                <select name="departamento_id">
                                    <option value="">Nenhum</option>
                                    <?php foreach ($departamentos as $d): ?>
                                        <option value="<?php echo (int)$d['id']; ?>"><?php echo htmlspecialchars($d['nome']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <h4 style="margin-top:16px;">Permissões iniciais (opcional)</h4>
                        <div class="form-grid">
                            <div class="permission-box">
                                <input type="hidden" name="permissions[horas_extras][__present]" value="1">
                                <input type="hidden" name="permissions[horas_extras][approve]" value="1">
                                <input type="hidden" name="permissions[horas_extras][cancel]" value="1">
                                <label style="display:block;margin-bottom:6px;"><strong>⏰ Horas Extras</strong></label>
                                <label style="display:inline-block;width:140px;"><input class="create-perm-checkbox" data-module="horas_extras" data-action="access" type="checkbox" name="permissions[horas_extras][access]" value="1"> Acessar</label>
                                <label style="display:inline-block;width:140px;"><input class="create-perm-checkbox" data-module="horas_extras" data-action="create" type="checkbox" name="permissions[horas_extras][create]" value="1"> Criar</label>
                            </div>
                            <div class="permission-box">
                                <input type="hidden" name="permissions[justificativa][__present]" value="1">
                                <input type="hidden" name="permissions[justificativa][approve]" value="1">
                                <input type="hidden" name="permissions[justificativa][cancel]" value="1">
                                <label style="display:block;margin-bottom:6px;"><strong>📋 Justificativa de Ponto</strong></label>
                                <label style="display:inline-block;width:140px;"><input class="create-perm-checkbox" data-module="justificativa" data-action="access" type="checkbox" name="permissions[justificativa][access]" value="1"> Acessar</label>
                                <label style="display:inline-block;width:140px;"><input class="create-perm-checkbox" data-module="justificativa" data-action="create" type="checkbox" name="permissions[justificativa][create]" value="1"> Criar</label>
                            </div>
                            <div class="permission-box">
                                <input type="hidden" name="permissions[troca_turno][__present]" value="1">
                                <input type="hidden" name="permissions[troca_turno][approve]" value="1">
                                <input type="hidden" name="permissions[troca_turno][cancel]" value="1">
                                <label style="display:block;margin-bottom:6px;"><strong>🔁 Troca de Turno</strong></label>
                                <label style="display:inline-block;width:140px;"><input class="create-perm-checkbox" data-module="troca_turno" data-action="access" type="checkbox" name="permissions[troca_turno][access]" value="1"> Acessar</label>
                                <label style="display:inline-block;width:140px;"><input class="create-perm-checkbox" data-module="troca_turno" data-action="create" type="checkbox" name="permissions[troca_turno][create]" value="1"> Criar</label>
                            </div>
                            <div class="permission-box">
                                <input type="hidden" name="permissions[servico_externo][__present]" value="1">
                                <input type="hidden" name="permissions[servico_externo][approve]" value="1">
                                <input type="hidden" name="permissions[servico_externo][cancel]" value="1">
                                <label style="display:block;margin-bottom:6px;"><strong>🔧 Serviço Externo</strong></label>
                                <label style="display:inline-block;width:140px;"><input class="create-perm-checkbox" data-module="servico_externo" data-action="access" type="checkbox" name="permissions[servico_externo][access]" value="1"> Acessar</label>
                                <label style="display:inline-block;width:140px;"><input class="create-perm-checkbox" data-module="servico_externo" data-action="create" type="checkbox" name="permissions[servico_externo][create]" value="1"> Criar</label>
                            </div>
                            <div class="permission-box">
                                <input type="hidden" name="permissions[consultar][__present]" value="1">
                                <label style="display:block;margin-bottom:6px;"><strong>🔎 Consultar</strong></label>
                                <label style="display:inline-block;width:140px;"><input class="create-perm-checkbox" data-module="consultar" data-action="access" type="checkbox" name="permissions[consultar][access]" value="1"> Acessar</label>
                            </div>
                        </div>
                        <div class="btn-group">
                            <button class="btn btn-primary" type="submit">Criar usuário</button>
                            <button class="btn btn-secondary" type="button" onclick="closeModal('createUserModal')">Cancelar</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <!-- Rodapé: link de voltar removido para reduzir duplicação (mantido o botão na navbar) -->
    </div>

    <script>
        (function () {
            const form = document.getElementById('secondaryValidationScanForm');
            const status = document.getElementById('secondaryScanStatus');
            if (!form || !status || <?php echo $canDetectValidation && $message === '' ? 'false' : 'true'; ?>) {
                return;
            }

            const csrfToken = form.querySelector('input[name="csrf_token"]')?.value;
            const fileInput = form.querySelector('#secondarySpreadsheetFile');
            const dropzone = form.querySelector('#secondaryUploadDropzone');
            const fileName = form.querySelector('#secondaryUploadFileName');
            const scanButton = form.querySelector('button[type="submit"]');
            const storageKey = 'secondary-validation-last-attempt';

            function updateSelectedFile(file) {
                if (!file) {
                    fileName.textContent = 'Colunas: Matrícula, CPF, Nome, Cargo e Setor';
                    scanButton.textContent = 'Detectar novos';
                    return false;
                }
                if (!file.name.toLowerCase().endsWith('.xlsx')) {
                    status.textContent = 'Selecione uma planilha no formato .xlsx.';
                    fileInput.value = '';
                    fileName.textContent = 'Colunas: Matrícula, CPF, Nome, Cargo e Setor';
                    scanButton.textContent = 'Detectar novos';
                    return false;
                }

                fileName.textContent = file.name;
                scanButton.textContent = 'Analisar planilha';
                status.textContent = '';
                return true;
            }

            fileInput.addEventListener('change', function () {
                updateSelectedFile(fileInput.files[0] || null);
            });
            dropzone.addEventListener('dragover', function (event) {
                event.preventDefault();
                dropzone.classList.add('is-dragover');
            });
            dropzone.addEventListener('dragleave', function () {
                dropzone.classList.remove('is-dragover');
            });
            dropzone.addEventListener('drop', function (event) {
                event.preventDefault();
                dropzone.classList.remove('is-dragover');
                const file = event.dataTransfer.files[0] || null;
                if (!updateSelectedFile(file)) {
                    return;
                }
                const transfer = new DataTransfer();
                transfer.items.add(file);
                fileInput.files = transfer.files;
            });

            async function checkForSecondarySpreadsheet() {
                if (document.visibilityState === 'hidden' || fileInput.files.length > 0) {
                    return;
                }

                try {
                    const body = new URLSearchParams({
                        action: 'check_employee_source_files',
                        csrf_token: csrfToken || ''
                    });
                    const response = await fetch(window.location.pathname, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                        body: body.toString(),
                        credentials: 'same-origin'
                    });
                    const result = await response.json();
                    if (!response.ok || !result.success) {
                        throw new Error(result.message || 'Falha ao verificar os arquivos das fontes de funcionários.');
                    }

                    if (result.reference_mode) {
                        status.textContent = 'Usando dados de referência; nenhuma fonte externa será consultada automaticamente.';
                        return;
                    }

                    if (!result.new_file) {
                        status.textContent = '';
                        return;
                    }

                    if (sessionStorage.getItem(storageKey) === result.fingerprint) {
                        return;
                    }
                    sessionStorage.setItem(storageKey, result.fingerprint);
                    status.textContent = 'Atualização detectada na fonte ' + result.changed_sources.join(' e ') + '. Iniciando a validação...';
                    form.requestSubmit();
                } catch (error) {
                    console.error('Employee source auto-detection failed:', error);
                    status.textContent = 'Não foi possível verificar automaticamente os arquivos das fontes de funcionários. Use “Detectar novos” para tentar novamente.';
                }
            }

            window.setTimeout(function () {
                checkForSecondarySpreadsheet();
                window.setInterval(checkForSecondarySpreadsheet, 60000);
            }, 1500);
        })();

        function openModal(id) {
            const modal = document.getElementById(id);
            if (modal) {
                modal.classList.add('active');
            }
        }

        function openCreateModal() {
            openModal('createUserModal');
            syncCreateAdminState();
        }

        function closeModal(id) {
            const modal = document.getElementById(id);
            if (modal) {
                modal.classList.remove('active');
            }
        }

        function setOffboardingSelection(checked) {
            document.querySelectorAll('.offboarding-select').forEach(function (checkbox) {
                checkbox.checked = checked;
            });
            updateOffboardingSelection();
        }

        function updateOffboardingSelection() {
            const checkboxes = Array.from(document.querySelectorAll('.offboarding-select'));
            const selectedCount = checkboxes.filter(function (checkbox) {
                return checkbox.checked;
            }).length;
            const countElement = document.getElementById('selectedOffboardingCount');
            const selectAll = document.getElementById('selectAllOffboarding');
            const submitButton = document.getElementById('bulkOffboardingSubmit');
            if (countElement) countElement.textContent = String(selectedCount);
            if (selectAll) {
                selectAll.checked = checkboxes.length > 0 && selectedCount === checkboxes.length;
                selectAll.indeterminate = selectedCount > 0 && selectedCount < checkboxes.length;
            }
            if (submitButton) submitButton.disabled = selectedCount === 0 || <?php echo $statusHistoryReady ? 'false' : 'true'; ?>;
        }

        let offboardingBulkConfirmed = false;

        function confirmOffboardingBulk(event) {
            if (offboardingBulkConfirmed) {
                offboardingBulkConfirmed = false;
                return true;
            }

            const selectedCount = document.querySelectorAll('.offboarding-select:checked').length;
            if (selectedCount === 0) {
                event.preventDefault();
                return false;
            }

            const form = document.getElementById('offboardingBulkForm');
            if (!form) {
                event.preventDefault();
                return false;
            }

            form.querySelectorAll('input[data-generated-offboarding-id]').forEach(function (input) {
                input.remove();
            });
            document.querySelectorAll('.offboarding-select:checked').forEach(function (checkbox) {
                const input = document.createElement('input');
                input.type = 'hidden';
                input.name = 'offboarding_ids[]';
                input.value = checkbox.value;
                input.dataset.generatedOffboardingId = 'true';
                form.appendChild(input);
            });

            const countElement = document.getElementById('offboardingBulkConfirmCount');
            const confirmModal = document.getElementById('offboardingBulkConfirmModal');
            if (!countElement || !confirmModal) {
                event.preventDefault();
                return false;
            }
            countElement.textContent = String(selectedCount);
            confirmModal.classList.add('active');
            document.getElementById('confirmOffboardingBulkButton')?.focus();
            event.preventDefault();
            return false;
        }

        function submitOffboardingBulk() {
            const form = document.getElementById('offboardingBulkForm');
            if (!form) {
                return;
            }
            offboardingBulkConfirmed = true;
            closeModal('offboardingBulkConfirmModal');
            form.requestSubmit();
        }

        document.querySelectorAll('.offboarding-select').forEach(function (checkbox) {
            checkbox.addEventListener('change', updateOffboardingSelection);
        });
        updateOffboardingSelection();

        function showTab(name) {
            const tabNames = ['dados', 'permissoes', 'historico', 'aprovacoes'];
            tabNames.forEach(function (tabName) {
                const panel = document.getElementById('tab-' + tabName);
                const button = document.getElementById('tab-button-' + tabName);
                if (panel) panel.style.display = tabName === name ? 'block' : 'none';
                if (button) button.setAttribute('aria-selected', tabName === name ? 'true' : 'false');
            });
            document.querySelectorAll('.permissions-modal-submit').forEach(function (button) {
                button.hidden = button.dataset.tab !== name;
            });
            const footerSummary = document.getElementById('permissionsFooterSummary');
            if (footerSummary) footerSummary.hidden = name !== 'permissoes';
        }

        const createPermissionDefaults = <?php echo json_encode([
            1 => getDefaultPermissionsForLevel(1),
            2 => getDefaultPermissionsForLevel(2),
            3 => getDefaultPermissionsForLevel(3),
            4 => getDefaultPermissionsForLevel(4),
            5 => getDefaultPermissionsForLevel(5),
            6 => getDefaultPermissionsForLevel(6),
            7 => getDefaultPermissionsForLevel(7),
        ], JSON_UNESCAPED_UNICODE); ?>;

        function syncCreatePermissionState() {
            const level = document.getElementById('createNivel')?.value || '1';
            const defaults = createPermissionDefaults[level] || createPermissionDefaults['1'];
            document.querySelectorAll('.create-perm-checkbox').forEach(function (checkbox) {
                checkbox.checked = defaults[checkbox.dataset.module]?.[checkbox.dataset.action] === '1';
            });
        }

        function syncCreateAdminState() {
            const select = document.getElementById('createNivel');
            const adminCheckbox = document.getElementById('createIsAdmin');
            if (!select || !adminCheckbox) return;
            if (select.value === '5') {
                adminCheckbox.checked = true;
            } else if (adminCheckbox.checked) {
                select.value = '5';
            }
            const funcionarioCheckbox = document.querySelector('#createUserModal input[name="funcionario"]');
            if (funcionarioCheckbox) {
                funcionarioCheckbox.checked = ['2', '3', '4', '6'].includes(select.value);
                funcionarioCheckbox.disabled = true;
            }
            if (adminCheckbox.checked) {
                select.value = '5';
            }
            syncCreatePermissionState();
        }

        function toggleSelectAll(moduleKey, checkbox) {
            const checked = checkbox.checked;
            document.querySelectorAll('.perm-checkbox[data-module="' + moduleKey + '"]').forEach(cb => cb.checked = checked);
            updateSummary();
        }

        function updateSelectAllCheckbox(moduleKey) {
            const checkboxes = document.querySelectorAll('.perm-checkbox[data-module="' + moduleKey + '"]');
            const selectAllCheckbox = document.querySelector('input[data-select-all="' + moduleKey + '"]');
            if (selectAllCheckbox) {
                const allChecked = Array.from(checkboxes).every(cb => cb.checked);
                selectAllCheckbox.checked = allChecked;
            }
        }

        function updateBulkSelection() {
            const selected = document.querySelectorAll('.user-select:checked');
            const toolbar = document.getElementById('bulkToolbar');
            const count = document.getElementById('selectedUsersCount');
            if (count) count.textContent = selected.length;
            if (toolbar) toolbar.hidden = selected.length === 0;
        }

        function openBulkPermissionsModal(scope) {
            scope = scope === 'department' ? 'department' : 'selected';
            const checked = Array.from(document.querySelectorAll('.user-select:checked'));
            if (scope === 'selected' && !checked.length) {
                alert('Selecione pelo menos um colaborador.');
                return;
            }

            const usersContainer = document.getElementById('bulkPermissionsUsers');
            const summary = document.getElementById('bulkPermissionsSummary');
            const modal = document.getElementById('bulkPermissionsModal');
            if (!usersContainer || !summary || !modal) return;

            usersContainer.innerHTML = '';
            checked.forEach(function (checkbox) {
                const row = checkbox.closest('tr') || checkbox.closest('.user-card');
                const name = row?.querySelector('.user-name, .user-cell strong')?.textContent?.trim()
                    || checkbox.getAttribute('aria-label')?.replace(/^Selecionar /, '')
                    || 'Colaborador';
                const chip = document.createElement('span');
                chip.className = 'bulk-permissions-user';
                chip.dataset.userId = checkbox.value;
                chip.textContent = name;
                usersContainer.appendChild(chip);
            });
            const scopeSelect = document.getElementById('bulkPermissionScope');
            if (scopeSelect) scopeSelect.value = scope;
            modal.classList.add('active');
            updateBulkPermissionScope();
            updateBulkPermissionsSummary();
        }

        function updateBulkPermissionScope() {
            const scope = document.getElementById('bulkPermissionScope')?.value || 'selected';
            const usersSection = document.getElementById('bulkPermissionUsersSection');
            const departmentSection = document.getElementById('bulkPermissionDepartmentSection');
            if (usersSection) usersSection.hidden = scope !== 'selected';
            if (departmentSection) departmentSection.hidden = scope !== 'department';
            updateBulkPermissionsSummary();
        }

        function closeBulkPermissionsModal() {
            const modal = document.getElementById('bulkPermissionsModal');
            if (modal) modal.classList.remove('active');
        }

        function updateBulkPermissionsSummary() {
            const scope = document.getElementById('bulkPermissionScope')?.value || 'selected';
            const checkedUsers = Array.from(document.querySelectorAll('.user-select:checked')).length;
            const checkedSystems = Array.from(document.querySelectorAll('input[name="bulk_system_keys[]"]:checked'));
            const summary = document.getElementById('bulkPermissionsSummary');
            if (!summary) return;
            if (scope === 'department') {
                const department = document.getElementById('bulkPermissionDepartment');
                const departmentName = department?.selectedOptions[0]?.textContent?.trim() || '';
                const target = department?.value
                    ? departmentName + ': todos os colaboradores ativos receberão acesso'
                    : 'Selecione um departamento para conceder os acessos aos colaboradores ativos.';
                summary.textContent = target + (checkedSystems.length ? ' a ' + checkedSystems.length + ' sistema(s).' : ' Selecione os sistemas.');
                return;
            }
            if (!checkedSystems.length) {
                summary.textContent = checkedUsers + ' colaborador(es) selecionado(s). Selecione os sistemas para aplicar.';
            } else {
                summary.textContent = checkedUsers + ' colaborador(es) receberão acesso a ' + checkedSystems.length + ' sistema(s).';
            }
        }

        document.getElementById('bulkPermissionsButton')?.addEventListener('click', function () { openBulkPermissionsModal('selected'); });
        document.getElementById('bulkDepartmentPermissionsButton')?.addEventListener('click', function () { openBulkPermissionsModal('department'); });
        document.getElementById('bulkPermissionScope')?.addEventListener('change', updateBulkPermissionScope);
        document.getElementById('bulkPermissionDepartment')?.addEventListener('change', updateBulkPermissionsSummary);
        document.querySelectorAll('input[name="bulk_system_keys[]"]').forEach(function (checkbox) {
            checkbox.addEventListener('change', updateBulkPermissionsSummary);
        });

        document.getElementById('bulkPermissionsApply')?.addEventListener('click', async function () {
            const scope = document.getElementById('bulkPermissionScope')?.value || 'selected';
            const checkedUsers = scope === 'selected'
                ? Array.from(document.querySelectorAll('.user-select:checked')).map(function (checkbox) { return checkbox.value; })
                : [];
            const departmentId = document.getElementById('bulkPermissionDepartment')?.value || '';
            const checkedSystems = Array.from(document.querySelectorAll('input[name="bulk_system_keys[]"]:checked')).map(function (checkbox) { return checkbox.value; });
            if (scope === 'selected' && !checkedUsers.length) {
                alert('Selecione pelo menos um colaborador.');
                return;
            }
            if (scope === 'department' && !departmentId) {
                alert('Selecione um departamento.');
                return;
            }
            if (!checkedSystems.length) {
                alert('Selecione pelo menos um sistema.');
                return;
            }

            const names = Array.from(document.querySelectorAll('.bulk-permissions-user')).map(function (chip) { return chip.textContent; });
            const departmentName = document.getElementById('bulkPermissionDepartment')?.selectedOptions[0]?.textContent?.trim() || '';
            const targetSummary = scope === 'department'
                ? 'todos os colaboradores ativos de ' + departmentName
                : checkedUsers.length + ' colaborador(es)' + (names.length ? ': ' + names.slice(0, 8).join(', ') + (names.length > 8 ? '...' : '') : '');
            if (!window.confirm('Conceder acesso a ' + targetSummary + ' em ' + checkedSystems.length + ' sistema(s)? Os demais acessos serão mantidos.')) {
                return;
            }

            const body = new URLSearchParams();
            body.set('action', 'bulk_save_permissions');
            body.set('csrf_token', <?php echo json_encode(getCsrfToken()); ?>);
            body.set('permission_scope', scope);
            if (scope === 'department') {
                body.set('department_id', departmentId);
            } else {
                checkedUsers.forEach(function (userId) { body.append('selected_users[]', userId); });
            }
            checkedSystems.forEach(function (systemKey) { body.append('system_keys[]', systemKey); });

            const button = document.getElementById('bulkPermissionsApply');
            if (button) {
                button.disabled = true;
                button.textContent = 'Aplicando...';
            }

            try {
                const response = await fetch(window.location.pathname, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                    credentials: 'same-origin',
                    body: body.toString()
                });
                const result = await response.json();
                if (!response.ok || !result.success) {
                    throw new Error(result.message || 'Falha ao aplicar permissões em massa.');
                }
                const departmentLabel = result.department ? ' do departamento ' + result.department : '';
                alert('Acessos concedidos a ' + result.granted + ' colaborador(es)' + departmentLabel + '.' + (result.failed ? ' ' + result.failed + ' falha(s).' : ''));
                closeBulkPermissionsModal();
            } catch (error) {
                alert(error.message || 'Não foi possível aplicar as permissões em massa.');
            } finally {
                if (button) {
                    button.disabled = false;
                    button.textContent = 'Aplicar permissões';
                }
            }
        });

        function closeBulkPermissionsModal() {
            const modal = document.getElementById('bulkPermissionsModal');
            if (modal) modal.classList.remove('active');
        }

        function setUsersView(view) {
            const list = document.getElementById('usersGrid');
            const cards = document.getElementById('usersCards');
            const listButton = document.getElementById('listViewButton');
            const cardsButton = document.getElementById('cardsViewButton');
            if (!list || !cards) return;
            const showingCards = view === 'cards';
            list.classList.toggle('is-hidden', showingCards);
            cards.classList.toggle('is-visible', showingCards);
            listButton?.classList.toggle('active', !showingCards);
            cardsButton?.classList.toggle('active', showingCards);
            window.localStorage.setItem('adminUsersView', showingCards ? 'cards' : 'list');
        }

        document.addEventListener('DOMContentLoaded', function () {
            const selectVisible = document.getElementById('selectVisibleUsers');
            const userCheckboxes = Array.from(document.querySelectorAll('.user-select'));
            if (selectVisible) {
                selectVisible.addEventListener('change', function () {
                    userCheckboxes.forEach(function (checkbox) {
                        checkbox.checked = selectVisible.checked;
                    });
                    updateBulkSelection();
                });
            }
            userCheckboxes.forEach(function (checkbox) {
                checkbox.addEventListener('change', function () {
                    if (!checkbox.checked && selectVisible) selectVisible.checked = false;
                    if (selectVisible && userCheckboxes.length > 0) {
                        selectVisible.checked = userCheckboxes.every(item => item.checked);
                    }
                    updateBulkSelection();
                });
            });
        });

        function initializeSelectAllCheckboxes() {
            const moduleKeys = new Set();
            document.querySelectorAll('.perm-checkbox').forEach(cb => {
                moduleKeys.add(cb.getAttribute('data-module'));
            });
            moduleKeys.forEach(moduleKey => {
                updateSelectAllCheckbox(moduleKey);
            });
        }

        function updateSummary() {
            const granted = document.querySelectorAll('.perm-checkbox:checked').length;
            const total = document.querySelectorAll('.perm-checkbox').length;
            const percent = total > 0 ? Math.round((granted / total) * 100) : 0;
            const grantedSummary = document.getElementById('grantedSummary');
            if (grantedSummary) grantedSummary.textContent = granted;
            const permsGrantedCount = document.getElementById('permsGrantedCount');
            if (permsGrantedCount) permsGrantedCount.textContent = granted;
            document.querySelectorAll('.permissions-percent').forEach(function (indicator) {
                indicator.textContent = percent + '%';
            });
            const progress = document.querySelector('.permissions-progress-track');
            if (progress) progress.setAttribute('aria-valuenow', String(percent));
            const progressFill = document.querySelector('.permissions-progress-fill');
            if (progressFill) progressFill.style.width = percent + '%';
        }

        function updateUserActiveStatus(isActive) {
            const stateClass = isActive ? 'is-active' : 'is-inactive';
            const otherStateClass = isActive ? 'is-inactive' : 'is-active';
            const headerStatus = document.getElementById('editUserHeaderStatus');
            const headerLabel = headerStatus?.querySelector('.edit-user-active-header-label');
            if (headerStatus) {
                headerStatus.classList.remove(otherStateClass);
                headerStatus.classList.add(stateClass);
            }
            if (headerLabel) headerLabel.textContent = isActive ? 'Ativo' : 'Inativo';

            const statusBadge = document.querySelector('.edit-user-active-badge');
            if (statusBadge) {
                statusBadge.classList.remove(otherStateClass);
                statusBadge.classList.add(stateClass);
                statusBadge.textContent = isActive ? 'Ativo' : 'Inativo';
            }
            const description = document.querySelector('.edit-user-active-description');
            if (description) description.textContent = isActive ? 'A conta está ativa.' : 'A conta está inativa.';
        }

        function updateSystemAccessStatus(checkbox) {
            const status = checkbox.parentElement.querySelector('.system-access-status');
            if (!status) return;
            status.textContent = checkbox.checked ? 'Permitido' : 'Bloqueado';
            status.classList.toggle('is-allowed', checkbox.checked);
            status.classList.toggle('is-blocked', !checkbox.checked);
            checkbox.closest('.system-access-item')?.classList.toggle('is-allowed', checkbox.checked);
        }

        function setSystemAccessSelection(allowed) {
            document.querySelectorAll('.system-access-checkbox').forEach(function(checkbox) {
                checkbox.checked = allowed;
                updateSystemAccessStatus(checkbox);
            });
        }

        document.querySelectorAll('.system-access-checkbox').forEach(function(checkbox) {
            checkbox.addEventListener('change', function() {
                updateSystemAccessStatus(checkbox);
            });
        });

        function setValidationSelection(checked) {
            document.querySelectorAll('.validation-select').forEach(function (checkbox) {
                checkbox.checked = checked;
            });
        }

        function confirmValidationApproval(event) {
            const selected = document.querySelectorAll('.validation-select:checked').length;
            if (!selected) {
                event.preventDefault();
                alert('Selecione pelo menos um funcionário.');
                return false;
            }
            if (event.submitter && event.submitter.value === 'reject_validation') {
                return true;
            }
            return window.confirm('Confirmar aprovação? Você está prestes a aprovar ' + selected + ' funcionário(s).');
        }

        document.querySelectorAll('.perm-checkbox').forEach(cb => {
            cb.addEventListener('change', function() {
                updateSelectAllCheckbox(this.getAttribute('data-module'));
                updateSummary();
            });
        });

        function applyUserFilters(event) {
            if (event.type === 'submit') {
                event.preventDefault();
            }
            const form = document.getElementById('userFiltersForm');
            const params = new URLSearchParams(new FormData(form));
            const searchValue = (params.get('search') || '').trim();

            params.set('page', '1');
            if (searchValue) {
                params.set('search', searchValue);
            } else {
                params.delete('search');
            }
            for (const key of ['department', 'status', 'level']) {
                if (!params.get(key)) {
                    params.delete(key);
                }
            }

            try {
                sessionStorage.setItem('adminUsersFilterScrollY', String(window.scrollY));
            } catch (error) {
                console.warn('Could not preserve scroll position while filtering users:', error);
            }
            window.location.href = window.location.pathname + '?' + params.toString();
        }

        function initializeAdminUsersToolbar() {
            const userFiltersForm = document.getElementById('userFiltersForm');
            if (!userFiltersForm) {
                return;
            }

            let searchDebounce;
            userFiltersForm.addEventListener('submit', function (event) {
                window.clearTimeout(searchDebounce);
                applyUserFilters(event);
            });

            const userSearch = document.getElementById('userSearch');
            if (userSearch) {
                userSearch.addEventListener('input', function () {
                    window.clearTimeout(searchDebounce);
                    searchDebounce = window.setTimeout(function () {
                        applyUserFilters({ type: 'input' });
                    }, 300);
                });
            }

            const toolbarMenus = Array.from(document.querySelectorAll('.users-toolbar-main details'));
            const filterMenu = document.querySelector('.users-toolbar-main .secondaryd-filter-menu');
            const filterPopover = filterMenu ? filterMenu.querySelector('.secondaryd-filter-popover') : null;
            const positionFilterPopover = function () {
                if (!filterMenu || !filterPopover || !filterMenu.open) {
                    return;
                }

                const trigger = filterMenu.querySelector('summary');
                const triggerBounds = trigger.getBoundingClientRect();
                const popoverWidth = Math.min(670, window.innerWidth - 32);
                const left = Math.max(16, Math.min(triggerBounds.left, window.innerWidth - popoverWidth - 16));
                const maxPopoverHeight = Math.min(440, window.innerHeight - 32);
                const spaceBelow = window.innerHeight - triggerBounds.bottom - 8;
                const placeAbove = spaceBelow < Math.min(200, maxPopoverHeight);
                const top = placeAbove
                    ? Math.max(16, triggerBounds.top - maxPopoverHeight - 8)
                    : triggerBounds.bottom + 8;
                filterPopover.style.position = 'fixed';
                filterPopover.style.top = top + 'px';
                filterPopover.style.left = left + 'px';
                filterPopover.style.right = 'auto';
                filterPopover.style.width = popoverWidth + 'px';
                filterPopover.style.maxHeight = Math.max(120, Math.min(maxPopoverHeight, window.innerHeight - top - 16)) + 'px';
                filterPopover.style.overflowY = 'auto';
                filterPopover.style.gridTemplateColumns = window.innerWidth <= 760
                    ? 'minmax(0, 1fr)'
                    : 'repeat(3, minmax(0, 1fr))';
            };

            toolbarMenus.forEach(function (menu) {
                menu.addEventListener('toggle', function () {
                    if (!menu.open) {
                        return;
                    }
                    toolbarMenus.forEach(function (otherMenu) {
                        if (otherMenu !== menu) {
                            otherMenu.open = false;
                        }
                    });
                    if (menu === filterMenu) {
                        positionFilterPopover();
                    }
                });
            });

            document.addEventListener('click', function (event) {
                if (event.target instanceof Element && event.target.closest('.users-toolbar-main details')) {
                    return;
                }
                toolbarMenus.forEach(function (menu) {
                    menu.open = false;
                });
            });

            window.addEventListener('resize', positionFilterPopover);
            positionFilterPopover();
        }

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initializeAdminUsersToolbar, { once: true });
        } else {
            initializeAdminUsersToolbar();
        }

        document.addEventListener('DOMContentLoaded', function() {
            syncCreateAdminState();
            initializeSelectAllCheckboxes();
            updateSummary();
            const editUserActive = document.getElementById('editUserActive');
            if (editUserActive) {
                editUserActive.addEventListener('change', function () {
                    updateUserActiveStatus(editUserActive.checked);
                });
            }
            if (document.getElementById('permissionsModal')) {
                showTab(<?php echo ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_approval_departments') ? "'aprovacoes'" : "'dados'"; ?>);
            }

            setUsersView(window.localStorage.getItem('adminUsersView') || 'list');

            const savedFilterScroll = sessionStorage.getItem('adminUsersFilterScrollY');
            if (savedFilterScroll !== null) {
                sessionStorage.removeItem('adminUsersFilterScrollY');
                const scrollY = Number(savedFilterScroll);
                if (Number.isFinite(scrollY)) {
                    requestAnimationFrame(function() {
                        requestAnimationFrame(function() {
                            window.scrollTo(0, scrollY);
                        });
                    });
                }
            }

            const serverTablePreferences = <?php echo is_string($adminUsersTablePreferencesJson) && $adminUsersTablePreferencesJson !== '' ? $adminUsersTablePreferencesJson : '{}'; ?>;
            const columnToggles = Array.from(document.querySelectorAll('[data-column-toggle]'));
            const columnStorageKey = 'adminUsersTablePreferences';
            let savedColumnState = {};
            try {
                savedColumnState = JSON.parse(window.localStorage.getItem(columnStorageKey) || '{}');
                if (!savedColumnState || typeof savedColumnState !== 'object' || Array.isArray(savedColumnState)) {
                    savedColumnState = {};
                }
            } catch (error) {
                console.warn('Could not restore admin user table column preferences:', error);
            }

            if (serverTablePreferences.hidden && typeof serverTablePreferences.hidden === 'object') {
                savedColumnState = serverTablePreferences.hidden;
            }

            const table = document.querySelector('#usersGrid .users-table');
            const defaultOrder = Array.from(table ? table.querySelectorAll('thead th[data-column-id]') : []).map(function (th) { return th.dataset.columnId; });
            let columnOrder = Array.isArray(serverTablePreferences.order) ? serverTablePreferences.order.filter(function (id) { return defaultOrder.includes(id); }) : defaultOrder.slice();
            defaultOrder.forEach(function (id) { if (!columnOrder.includes(id)) columnOrder.push(id); });

            const widths = serverTablePreferences.widths && typeof serverTablePreferences.widths === 'object' ? serverTablePreferences.widths : {};

            function saveTablePreferences() {
                const hidden = {};
                columnToggles.forEach(function (item) { hidden[item.dataset.columnToggle] = item.checked; });
                const currentWidths = {};
                if (table) {
                    table.querySelectorAll('th[data-column-id]').forEach(function (th) {
                        currentWidths[th.dataset.columnId] = th.getBoundingClientRect().width;
                    });
                }
                const prefs = { hidden: hidden, widths: currentWidths, order: columnOrder, view: window.localStorage.getItem('adminUsersView') || 'list' };
                window.localStorage.setItem(columnStorageKey, JSON.stringify(prefs));
                const body = new URLSearchParams();
                body.set('action', 'save_table_preferences');
                body.set('csrf_token', <?php echo json_encode(getCsrfToken()); ?>);
                body.set('preferences', JSON.stringify(prefs));
                fetch(window.location.pathname, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                    credentials: 'same-origin',
                    body: body.toString()
                }).catch(function (error) { console.warn('Could not persist table preferences:', error); });
            }

            function applyColumnVisibility() {
                columnToggles.forEach(function (toggle) {
                    const columnId = toggle.dataset.columnToggle;
                    document.querySelectorAll('.users-table [data-column-id]').forEach(function (cell) {
                        if (cell.dataset.columnId === columnId) {
                            cell.classList.toggle('column-hidden', !toggle.checked);
                        }
                    });
                });
            }

            function applyColumnWidths() {
                if (!table) return;
                table.querySelectorAll('th[data-column-id]').forEach(function (th) {
                    const width = Number(widths[th.dataset.columnId]);
                    if (Number.isFinite(width) && width > 0) {
                        th.style.width = Math.max(70, Math.min(420, width)) + 'px';
                        table.querySelectorAll('td[data-column-id="' + th.dataset.columnId + '"]').forEach(function (td) { td.style.width = th.style.width; });
                    }
                });
            }

            function reorderTableColumns(order) {
                if (!table) return;
                const theadRow = table.querySelector('thead tr');
                const fixedCheckbox = theadRow?.querySelector('th:first-child');
                const thMap = {};
                table.querySelectorAll('thead th[data-column-id]').forEach(function (th) { thMap[th.dataset.columnId] = th; });
                order.forEach(function (id) {
                    if (thMap[id] && fixedCheckbox) theadRow.appendChild(thMap[id]);
                });
                table.querySelectorAll('tbody tr').forEach(function (tr) {
                    const fixedTd = tr.querySelector('td:first-child');
                    const tdMap = {};
                    tr.querySelectorAll('td[data-column-id]').forEach(function (td) { tdMap[td.dataset.columnId] = td; });
                    order.forEach(function (id) {
                        if (tdMap[id] && fixedTd) tr.appendChild(tdMap[id]);
                    });
                });
                columnOrder = order;
            }

            function autoFitColumn(th) {
                if (!table || !th) return;
                const canvas = document.createElement('canvas');
                const context = canvas.getContext('2d');
                const headerStyle = window.getComputedStyle(th);
                context.font = headerStyle.fontWeight + ' ' + headerStyle.fontSize + ' ' + headerStyle.fontFamily;
                let maxWidth = context.measureText(th.textContent.trim()).width + 34;
                table.querySelectorAll('td[data-column-id="' + th.dataset.columnId + '"]').forEach(function (td) {
                    const style = window.getComputedStyle(td);
                    context.font = style.fontWeight + ' ' + style.fontSize + ' ' + style.fontFamily;
                    maxWidth = Math.max(maxWidth, context.measureText(td.textContent.trim()).width + 30);
                });
                const fitted = Math.max(90, Math.min(420, Math.ceil(maxWidth)));
                th.style.width = fitted + 'px';
                table.querySelectorAll('td[data-column-id="' + th.dataset.columnId + '"]').forEach(function (td) { td.style.width = fitted + 'px'; });
                saveTablePreferences();
            }

            function autoFitAllColumns() {
                if (!table) return;
                table.querySelectorAll('th[data-column-id]').forEach(autoFitColumn);
                saveTablePreferences();
            }

            function resetColumnLayout() {
                if (!table) return;
                table.querySelectorAll('th[data-column-id], td[data-column-id]').forEach(function (cell) { cell.style.width = ''; cell.classList.remove('column-hidden'); });
                columnToggles.forEach(function (toggle) { toggle.checked = true; });
                columnOrder = defaultOrder.slice();
                reorderTableColumns(columnOrder);
                applyColumnVisibility();
                window.localStorage.removeItem(columnStorageKey);
                saveTablePreferences();
            }

            // Aplicar estado salvo
            applyColumnVisibility();
            applyColumnWidths();
            reorderTableColumns(columnOrder);

            columnToggles.forEach(function (toggle) {
                toggle.addEventListener('change', function () {
                    applyColumnVisibility();
                    saveTablePreferences();
                });
            });

            if (table) {
                table.querySelectorAll('th[data-column-id]').forEach(function (th) {
                    th.draggable = true;
                    let label = th.querySelector('.column-label');
                    if (!label) {
                        const textNodes = Array.from(th.childNodes).filter(function (node) {
                            return node.nodeType === Node.TEXT_NODE && node.textContent.trim() !== '';
                        });
                        const headerText = textNodes.map(function (node) { return node.textContent.trim(); }).join(' ').trim();
                        textNodes.forEach(function (node) { node.remove(); });
                        label = document.createElement('span');
                        label.className = 'column-label';
                        label.textContent = headerText;
                        th.insertBefore(label, th.firstChild);
                    }
                    if (th.querySelector('.column-resizer')) return;
                    const resizer = document.createElement('span');
                    resizer.className = 'column-resizer';
                    resizer.title = 'Arrastar para ajustar; duplo clique para AutoFit';
                    th.appendChild(resizer);

                    resizer.addEventListener('mousedown', function (event) {
                        event.preventEventDefault?.();
                        event.preventDefault();
                        event.stopPropagation();
                        const startX = event.clientX;
                        const startWidth = th.getBoundingClientRect().width;
                        function onMove(moveEvent) {
                            const nextWidth = Math.max(70, Math.min(420, startWidth + moveEvent.clientX - startX));
                            th.style.width = nextWidth + 'px';
                            table.querySelectorAll('td[data-column-id="' + th.dataset.columnId + '"]').forEach(function (td) { td.style.width = nextWidth + 'px'; });
                        }
                        function onUp() {
                            document.removeEventListener('mousemove', onMove);
                            document.removeEventListener('mouseup', onUp);
                            saveTablePreferences();
                        }
                        document.addEventListener('mousemove', onMove);
                        document.addEventListener('mouseup', onUp);
                    });
                    resizer.addEventListener('dblclick', function (event) { event.preventEvent(); event.preventDefault(); event.stopPropagation(); autoFitColumn(th); });

                    th.addEventListener('dragstart', function (event) { th.classList.add('dragging'); event.dataTransfer.effectAllowed = 'move'; event.dataTransfer.setData('text/plain', th.dataset.columnId); });
                    th.addEventListener('dragend', function () { th.classList.remove('dragging'); table.querySelectorAll('th.drag-over').forEach(function (item) { item.classList.remove('drag-over'); }); });
                    th.addEventListener('dragover', function (event) { event.preventDefault(); th.classList.add('drag-over'); });
                    th.addEventListener('dragleave', function () { th.classList.remove('drag-over'); });
                    th.addEventListener('drop', function (event) {
                        event.preventDefault();
                        th.classList.remove('drag-over');
                        const sourceId = event.dataTransfer.getData('text/plain');
                        const targetId = th.dataset.columnId;
                        if (!sourceId || sourceId === targetId) return;
                        const nextOrder = columnOrder.filter(function (id) { return id !== sourceId; });
                        const targetIndex = nextOrder.indexOf(targetId);
                        nextOrder.splice(targetIndex < 0 ? nextOrder.length : targetIndex, 0, sourceId);
                        reorderTableColumns(nextOrder);
                        saveTablePreferences();
                    });
                });
            }

            document.getElementById('autoFitAllColumns')?.addEventListener('click', autoFitAllColumns);
            document.getElementById('resetColumnLayout')?.addEventListener('click', resetColumnLayout);
        });
    </script>
</body>

</html>