<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/AppConfig.php';

appLoadEnvFile(dirname(__DIR__) . '/.env');
$config = intranetDbConfig();

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $server = new mysqli($config['host'], $config['user'], $config['password'], '', $config['port']);
    $database = $server->real_escape_string($config['database']);
    $server->query("CREATE DATABASE IF NOT EXISTS `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $server->select_db($config['database']);
} catch (Throwable $exception) {
    fwrite(STDERR, "Não foi possível conectar ao MySQL/MariaDB: " . $exception->getMessage() . PHP_EOL);
    exit(1);
}

$server->query(
    "CREATE TABLE IF NOT EXISTS usuarios (
        id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        login VARCHAR(50) NOT NULL UNIQUE,
        matricula VARCHAR(20) DEFAULT NULL,
        login_alias VARCHAR(100) DEFAULT NULL,
        nome VARCHAR(100) NOT NULL,
        email VARCHAR(100) NOT NULL,
        senha VARCHAR(255) NOT NULL,
        ativo TINYINT(1) NOT NULL DEFAULT 1,
        nivel INT NOT NULL DEFAULT 1,
        funcionario TINYINT(1) NOT NULL DEFAULT 0,
        setor VARCHAR(100) DEFAULT NULL,
        departamento_id INT UNSIGNED DEFAULT NULL,
        permissions LONGTEXT DEFAULT NULL,
        data_criacao TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        ultimo_acesso DATETIME DEFAULT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
);
$server->query('ALTER TABLE usuarios MODIFY id INT NOT NULL');
$permissionsColumn = $server->query("SHOW COLUMNS FROM usuarios LIKE 'permissions'");
if ($permissionsColumn && $permissionsColumn->num_rows === 0) {
    $server->query('ALTER TABLE usuarios ADD COLUMN permissions LONGTEXT DEFAULT NULL');
}
$forEachUserColumn = [
    'cargo' => 'VARCHAR(150) DEFAULT NULL',
    'aprovacao_inicial_configurada' => 'TINYINT(1) NOT NULL DEFAULT 0',
];
foreach ($forEachUserColumn as $columnName => $definition) {
    $column = $server->query("SHOW COLUMNS FROM usuarios LIKE '$columnName'");
    if ($column && $column->num_rows === 0) {
        $server->query("ALTER TABLE usuarios ADD COLUMN $columnName $definition");
    }
}

$server->query(
    "CREATE TABLE IF NOT EXISTS departamentos (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        codigo VARCHAR(50) DEFAULT NULL,
        nome VARCHAR(100) NOT NULL,
        ativo TINYINT(1) NOT NULL DEFAULT 1
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
);
$departamentoAtivo = $server->query("SHOW COLUMNS FROM departamentos LIKE 'ativo'");
if ($departamentoAtivo && $departamentoAtivo->num_rows === 0) {
    $server->query('ALTER TABLE departamentos ADD COLUMN ativo TINYINT(1) NOT NULL DEFAULT 1');
}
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
$server->query(
    'DELETE d1 FROM departamentos d1
     INNER JOIN departamentos d2
       ON d1.id > d2.id
      AND (d1.codigo = d2.codigo OR d1.nome = d2.nome)'
);
foreach ($standardDepartments as $code => $name) {
    $codeEscaped = $server->real_escape_string($code);
    $nameEscaped = $server->real_escape_string($name);
    $existingDepartment = $server->query(
        "SELECT id FROM departamentos WHERE codigo = '$codeEscaped' OR nome = '$nameEscaped' LIMIT 1"
    );
    if ($existingDepartment && $existingDepartment->num_rows === 0) {
        $departmentStatement = $server->prepare(
            'INSERT INTO departamentos (codigo, nome, ativo) VALUES (?, ?, 1)'
        );
        $departmentStatement->bind_param('ss', $code, $name);
        $departmentStatement->execute();
        $departmentStatement->close();
    }
}

$server->query('DROP TABLE IF EXISTS sistemas_dashboard');
$server->query(
    "CREATE TABLE sistemas_dashboard (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        nome VARCHAR(120) NOT NULL,
        descricao VARCHAR(255) NOT NULL,
        url VARCHAR(500) NOT NULL,
        icone VARCHAR(20) NOT NULL DEFAULT '🔗',
        access_key VARCHAR(100) DEFAULT NULL,
        status_manual VARCHAR(30) DEFAULT NULL,
        status_observacao VARCHAR(255) DEFAULT NULL,
        criado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        atualizado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
);

$server->query('DROP TABLE IF EXISTS usuario_sistema_acessos');
$server->query(
    "CREATE TABLE usuario_sistema_acessos (
        user_id INT NOT NULL,
        system_key VARCHAR(100) NOT NULL,
        allowed TINYINT(1) NOT NULL DEFAULT 0,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (user_id, system_key),
        KEY idx_usuario_sistema_acessos_system (system_key)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
);

$server->query('DROP TABLE IF EXISTS usuario_sistema_favoritos');
$server->query(
    "CREATE TABLE usuario_sistema_favoritos (
        user_id INT NOT NULL,
        system_id INT UNSIGNED NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (user_id, system_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
);

$server->query(
    "CREATE TABLE IF NOT EXISTS user_theme_preferences (
        user_id INT UNSIGNED NOT NULL PRIMARY KEY,
        theme VARCHAR(20) NOT NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
);

$server->query('DROP TABLE IF EXISTS dashboard_comunicados');
$server->query(
    "CREATE TABLE dashboard_comunicados (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        titulo VARCHAR(150) NOT NULL,
        conteudo TEXT NOT NULL,
        anexos_json LONGTEXT NULL,
        tipo VARCHAR(20) NOT NULL DEFAULT 'comunicado',
        destaque TINYINT(1) NOT NULL DEFAULT 0,
        ativo TINYINT(1) NOT NULL DEFAULT 1,
        criado_por INT NOT NULL,
        criado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        atualizado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
);

$server->query(
    "CREATE TABLE IF NOT EXISTS dashboard_manual_status (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        system_id INT UNSIGNED NOT NULL,
        status VARCHAR(30) DEFAULT NULL,
        observacao VARCHAR(255) DEFAULT NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
);

$adminLogin = appEnv('PORTFOLIO_ADMIN_LOGIN', 'admin');
$adminPasswordPlain = appEnv('PORTFOLIO_ADMIN_PASSWORD', '');
if ($adminPasswordPlain === '') {
    $adminPasswordPlain = bin2hex(random_bytes(10));
}
$adminPassword = password_hash($adminPasswordPlain, PASSWORD_DEFAULT);
$demoCpf = (string)random_int(10000000000, 99999999999);
$demoCpfPassword = password_hash($demoCpf, PASSWORD_DEFAULT);
$fullPermissions = json_encode([
    'horas_extras' => ['access' => '1', 'view' => '1', 'approve' => '1', 'manage' => '1'],
    'justificativa' => ['access' => '1', 'view' => '1', 'approve' => '1', 'manage' => '1'],
    'troca_turno' => ['access' => '1', 'view' => '1', 'approve' => '1', 'manage' => '1'],
    'servico_externo' => ['access' => '1', 'view' => '1', 'approve' => '1', 'manage' => '1'],
    'consultar' => ['access' => '1', 'view' => '1'],
    'central' => ['access' => '1', 'manage' => '1'],
    'admin_users' => ['access' => '1', 'manage' => '1'],
], JSON_UNESCAPED_UNICODE);
$demoPermissions = json_encode([
    'horas_extras' => ['access' => '1', 'view' => '1', 'create' => '1'],
    'justificativa' => ['access' => '1', 'view' => '1', 'create' => '1'],
    'troca_turno' => ['access' => '1', 'view' => '1', 'create' => '1'],
    'servico_externo' => ['access' => '1', 'view' => '1', 'create' => '1'],
], JSON_UNESCAPED_UNICODE);

$statement = $server->prepare(
    'INSERT INTO usuarios (login, matricula, login_alias, nome, email, senha, ativo, nivel, funcionario, permissions)
     VALUES (?, ?, ?, ?, ?, ?, 1, ?, 1, ?)
     ON DUPLICATE KEY UPDATE nome = VALUES(nome), email = VALUES(email), senha = VALUES(senha),
                               ativo = 1, nivel = VALUES(nivel), permissions = VALUES(permissions)'
);

$adminMatricula = '0001';
$adminAlias = 'admin';
$adminName = 'Administrador Demo';
$adminEmail = 'user@example.test';
$adminLevel = 5;
$statement->bind_param(
    'ssssssis',
    $adminLogin,
    $adminMatricula,
    $adminAlias,
    $adminName,
    $adminEmail,
    $adminPassword,
    $adminLevel,
    $fullPermissions
);
$statement->execute();
$statement->close();

$demoLogin = 'demo';
$demoMatricula = '1001';
$demoAlias = 'usuario-demo';
$demoName = 'Usuário Demonstrativo';
$demoEmail = 'user@example.test';
$demoLevel = 1;
$statement = $server->prepare(
    'INSERT INTO usuarios (login, matricula, login_alias, nome, email, senha, ativo, nivel, funcionario, permissions)
     VALUES (?, ?, ?, ?, ?, ?, 1, ?, 1, ?)
     ON DUPLICATE KEY UPDATE nome = VALUES(nome), email = VALUES(email), senha = VALUES(senha),
                               ativo = 1, nivel = VALUES(nivel), permissions = VALUES(permissions)'
);
$statement->bind_param(
    'ssssssis',
    $demoLogin,
    $demoMatricula,
    $demoAlias,
    $demoName,
    $demoEmail,
    $demoCpfPassword,
    $demoLevel,
    $demoPermissions
);
$statement->execute();
$statement->close();

$fictionalUsers = [
    ['gestor.demo', '2001', 'Gestor Demonstrativo', 'user@example.test', 7, 'Gestor de Departamento', $demoPermissions],
    ['supervisor.demo', '3001', 'Supervisor Demonstrativo', 'user@example.test', 4, 'Supervisor', $demoPermissions],
    ['rh.demo', '4001', 'Analista RH Demonstrativo', 'user@example.test', 6, 'Recursos Humanos', $fullPermissions],
    ['colaborador.demo', '5001', 'Colaborador Demonstrativo', 'user@example.test', 1, 'Colaborador', $demoPermissions],
    ['restrito.demo', '6001', 'Usuário Restrito Demonstrativo', 'user@example.test', 1, 'Colaborador', '{}'],
];

$fictionalStatement = $server->prepare(
    'INSERT INTO usuarios (login, matricula, login_alias, nome, email, senha, ativo, nivel, funcionario, cargo, permissions)
     VALUES (?, ?, ?, ?, ?, ?, 1, ?, 1, ?, ?)
     ON DUPLICATE KEY UPDATE nome = VALUES(nome), email = VALUES(email), senha = VALUES(senha),
                               ativo = 1, nivel = VALUES(nivel), cargo = VALUES(cargo),
                               permissions = VALUES(permissions)'
);
$generatedFictionalPasswords = [];
foreach ($fictionalUsers as $fictionalUser) {
    [$login, $matricula, $name, $email, $level, $cargo, $permissions] = $fictionalUser;
    $fictionalPassword = bin2hex(random_bytes(8));
    $passwordHash = password_hash($fictionalPassword, PASSWORD_DEFAULT);
    $fictionalStatement->bind_param(
        'ssssssiss',
        $login,
        $matricula,
        $login,
        $name,
        $email,
        $passwordHash,
        $level,
        $cargo,
        $permissions
    );
    $fictionalStatement->execute();
    $generatedFictionalPasswords[$login] = $fictionalPassword;
}
$fictionalStatement->close();

$adminLoginEscaped = $server->real_escape_string($adminLogin);
$adminId = (int)$server->query("SELECT id FROM usuarios WHERE login = '$adminLoginEscaped'")->fetch_assoc()['id'];
$demoId = (int)$server->query("SELECT id FROM usuarios WHERE login = 'demo'")->fetch_assoc()['id'];

$server->query(
    "INSERT IGNORE INTO sistemas_dashboard (nome, descricao, url, icone, access_key, status_manual) VALUES
    ('Dashboard', 'Visão geral dos indicadores e comunicados.', '/index.php', '📊', 'dashboard', 'operacional'),
    ('Gestão de Ehs', 'Segurança do trabalho e acompanhamento de inspeções.', '/index.php', '🏭', 'gestao_ehs', 'operacional'),
    ('Monitor de impressão', 'Operação de impressoras e monitoramento de toner.', '/index.php', '🖨️', 'impressao_monitor', 'operacional'),
    ('Welcome Board', 'Tela de boas-vindas e comunicados internos.', '/index.php', '👋', 'welcome_board', 'operacional'),
    ('Recursos Humanos', 'Solicitações, aprovações e acompanhamento de RH.', '/rh/', '👥', 'solicitacao_rh', 'operacional'),
    ('Chamados', 'Suporte técnico e atendimento de chamados de TI.', '/index.php', '🛠️', 'chamados_ti', 'operacional'),
    ('Expedição', 'Consulta e acompanhamento de processos de expedição.', '/index.php', '📦', 'conferencia_expedicao', 'operacional'),
    ('Programação', 'Inventário e controle de faróis em processo.', '/index.php', '📈', 'inv_programacao', 'operacional'),
    ('PPC Monitor', 'Monitoramento e indicadores do planejamento de produção.', '/index.php', '📊', 'ppc_monitor', 'operacional'),
    ('Administração', 'Usuários, permissões e configurações do portal.', '/admin_users.php', '⚙️', 'admin', 'operacional')"
);

$systemRows = $server->query('SELECT id, access_key FROM sistemas_dashboard');
if ($systemRows) {
    $accessStatement = $server->prepare(
        'INSERT IGNORE INTO usuario_sistema_acessos (user_id, system_key, allowed) VALUES (?, ?, 1)'
    );
    while ($system = $systemRows->fetch_assoc()) {
        $systemKey = (string)$system['access_key'];
        $accessStatement->bind_param('is', $adminId, $systemKey);
        $accessStatement->execute();
        if (in_array($systemKey, ['dashboard', 'chamados_ti', 'solicitacao_rh'], true)) {
            $accessStatement->bind_param('is', $demoId, $systemKey);
            $accessStatement->execute();
        }
    }
    $accessStatement->close();
}

echo "Banco local preparado com sucesso: {$config['database']}" . PHP_EOL;
echo "Usuários demo:" . PHP_EOL;
echo "  {$adminLogin} / {$adminPasswordPlain}" . PHP_EOL;
echo "  demo / {$demoCpf}" . PHP_EOL;
foreach ($generatedFictionalPasswords as $login => $password) {
    echo "  {$login} / {$password}" . PHP_EOL;
}
