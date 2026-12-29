<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/AppConfig.php';
appLoadEnvFile(dirname(__DIR__) . '/.env');

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function rhValue(?string $value): string
{
    $value = trim((string)$value);
    if ($value !== '' && str_starts_with($value, "\xEF\xBB\xBF")) {
        $value = substr($value, 3);
    }
    if ($value !== '' && !mb_check_encoding($value, 'UTF-8')) {
        $value = mb_convert_encoding($value, 'UTF-8', ['ISO-8859-1', 'Windows-1252']);
    }
    return trim(str_replace(["\r", "\n"], ' ', $value));
}

function rhCpf(?string $value): string
{
    return preg_replace('/\D+/', '', rhValue($value)) ?? '';
}

function rhDate(?string $value): ?string
{
    $value = rhValue($value);
    if ($value === '') {
        return null;
    }
    $date = DateTime::createFromFormat('d/m/Y', $value);
    return $date ? $date->format('Y-m-d') : null;
}

function rhDecimal(?string $value): ?string
{
    $value = rhValue($value);
    if ($value === '') {
        return null;
    }
    $value = str_replace('.', '', $value);
    $value = str_replace(',', '.', $value);
    return is_numeric($value) ? number_format((float)$value, 2, '.', '') : null;
}

function readRhCsv(string $path, string $source): array
{
    $handle = @fopen($path, 'rb');
    if ($handle === false) {
        throw new RuntimeException('Não foi possível abrir um arquivo de origem configurado.');
    }
    fgetcsv($handle, 0, ';');
    $rows = [];
    while (($row = fgetcsv($handle, 0, ';')) !== false) {
        if (count($row) < 29) {
            continue;
        }
        $rows[] = [
            'source' => $source,
            'cpf' => rhCpf($row[2] ?? ''),
            'matricula' => rhValue($row[4] ?? ''),
            'nome' => rhValue($row[5] ?? ''),
            'funcao_codigo' => rhValue($row[6] ?? ''),
            'cargo' => rhValue($row[7] ?? ''),
            'email' => strtolower(rhValue($row[8] ?? '')),
            'empresa_codigo' => rhValue($row[9] ?? ''),
            'empresa_razao_social' => rhValue($row[10] ?? ''),
            'estabelecimento_codigo' => rhValue($row[11] ?? ''),
            'estabelecimento_nome' => rhValue($row[12] ?? ''),
            'centro_custo_codigo' => rhValue($row[13] ?? ''),
            'centro_custo_nome' => rhValue($row[14] ?? ''),
            'data_nascimento' => rhDate($row[15] ?? ''),
            'data_admissao' => rhDate($row[16] ?? ''),
            'data_vigencia_funcao' => rhDate($row[17] ?? ''),
            'data_desligamento' => rhDate($row[18] ?? ''),
            'horas_mensais' => rhDecimal($row[19] ?? ''),
            'tipo_salario' => rhValue($row[20] ?? ''),
            'sexo' => rhValue($row[21] ?? ''),
            'grau_instrucao' => rhValue($row[22] ?? ''),
            'vinculo_empregaticio' => rhValue($row[25] ?? ''),
            'codigo_rescisao' => rhValue($row[26] ?? ''),
            'nome_rescisao' => rhValue($row[27] ?? ''),
            'situacao_rh' => rhValue($row[28] ?? '') ?: ($source === 'TERMINATED' ? 'Desligado' : 'Ativo'),
        ];
    }
    fclose($handle);
    return $rows;
}

function ensureColumns(PDO $pdo): void
{
    $columns = [
        'cpf' => 'VARCHAR(11) DEFAULT NULL',
        'cargo' => 'VARCHAR(255) DEFAULT NULL',
        'setor' => 'VARCHAR(255) DEFAULT NULL',
        'funcao_codigo' => 'VARCHAR(50) DEFAULT NULL',
        'empresa_codigo' => 'VARCHAR(30) DEFAULT NULL',
        'empresa_razao_social' => 'VARCHAR(255) DEFAULT NULL',
        'estabelecimento_codigo' => 'VARCHAR(30) DEFAULT NULL',
        'estabelecimento_nome' => 'VARCHAR(255) DEFAULT NULL',
        'centro_custo_codigo' => 'VARCHAR(30) DEFAULT NULL',
        'centro_custo_nome' => 'VARCHAR(255) DEFAULT NULL',
        'data_nascimento' => 'DATE DEFAULT NULL',
        'data_admissao' => 'DATE DEFAULT NULL',
        'data_vigencia_funcao' => 'DATE DEFAULT NULL',
        'data_desligamento' => 'DATE DEFAULT NULL',
        'horas_mensais' => 'DECIMAL(10,2) DEFAULT NULL',
        'tipo_salario' => 'VARCHAR(30) DEFAULT NULL',
        'sexo' => 'VARCHAR(30) DEFAULT NULL',
        'grau_instrucao' => 'VARCHAR(150) DEFAULT NULL',
        'vinculo_empregaticio' => 'VARCHAR(100) DEFAULT NULL',
        'codigo_rescisao' => 'VARCHAR(30) DEFAULT NULL',
        'nome_rescisao' => 'VARCHAR(255) DEFAULT NULL',
        'situacao_rh' => 'VARCHAR(80) DEFAULT NULL',
    ];
    foreach ($columns as $name => $definition) {
        if ($pdo->query("SHOW COLUMNS FROM usuarios LIKE '$name'")->fetchColumn() === false) {
            $pdo->exec("ALTER TABLE usuarios ADD COLUMN `$name` $definition");
        }
    }
    if ($pdo->query("SHOW INDEX FROM usuarios WHERE Key_name = 'idx_usuarios_cpf'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE usuarios ADD INDEX idx_usuarios_cpf (cpf)');
    }
}

$dryRun = in_array('--dry-run', $argv, true);
$files = [
    'ACTIVE' => appEnv('PRIMARY_STAFF_CSV_PATH'),
    'TERMINATED' => appEnv('PRIMARY_TERMINATED_STAFF_CSV_PATH'),
];
foreach ($files as $source => $file) {
    if ($file === '' || !is_file($file) || !is_readable($file)) {
        $setting = $source === 'ACTIVE' ? 'PRIMARY_STAFF_CSV_PATH' : 'PRIMARY_TERMINATED_STAFF_CSV_PATH';
        fwrite(STDERR, 'Configure um arquivo legível em ' . $setting . '.' . PHP_EOL);
        exit(1);
    }
}

try {
    $dbConfig = intranetDbConfig();
    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        $dbConfig['host'],
        $dbConfig['port'],
        $dbConfig['database']
    );
    $pdo = new PDO($dsn, $dbConfig['user'], $dbConfig['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $rows = array_merge(
        readRhCsv($files['ACTIVE'], 'ACTIVE'),
        readRhCsv($files['TERMINATED'], 'TERMINATED')
    );

    $hasCpf = $pdo->query("SHOW COLUMNS FROM usuarios LIKE 'cpf'")->fetchColumn() !== false;
    if (!$dryRun) {
        $pdo->beginTransaction();
        ensureColumns($pdo);
        $hasCpf = true;
    }

    $byCpf = $hasCpf ? $pdo->prepare('SELECT id FROM usuarios WHERE cpf = :cpf LIMIT 1') : null;
    $byMatricula = $pdo->prepare('SELECT id FROM usuarios WHERE matricula = :matricula LIMIT 1');
    $update = $pdo->prepare('UPDATE usuarios SET cpf=:cpf, nome=:nome, email=CASE WHEN :email_check <> \'\' THEN :email ELSE email END, matricula=:matricula, cargo=:cargo, setor=:setor, funcao_codigo=:funcao_codigo, empresa_codigo=:empresa_codigo, empresa_razao_social=:empresa_razao_social, estabelecimento_codigo=:estabelecimento_codigo, estabelecimento_nome=:estabelecimento_nome, centro_custo_codigo=:centro_custo_codigo, centro_custo_nome=:centro_custo_nome, data_nascimento=:data_nascimento, data_admissao=:data_admissao, data_vigencia_funcao=:data_vigencia_funcao, data_desligamento=:data_desligamento, horas_mensais=:horas_mensais, tipo_salario=:tipo_salario, sexo=:sexo, grau_instrucao=:grau_instrucao, vinculo_empregaticio=:vinculo_empregaticio, codigo_rescisao=:codigo_rescisao, nome_rescisao=:nome_rescisao, situacao_rh=:situacao_rh, funcionario=1 WHERE id=:id');

    $stats = ['matched_cpf' => 0, 'matched_matricula' => 0, 'not_found' => 0, 'updated' => 0, 'invalid' => 0];
    foreach ($rows as $row) {
        if (strlen($row['cpf']) !== 11 || $row['matricula'] === '') {
            $stats['invalid']++;
            continue;
        }
        $id = false;
        $match = 'cpf';
        if ($byCpf !== null) {
            $byCpf->execute([':cpf' => $row['cpf']]);
            $id = $byCpf->fetchColumn();
        }
        if ($id === false) {
            $match = 'matricula';
            $byMatricula->execute([':matricula' => $row['matricula']]);
            $id = $byMatricula->fetchColumn();
        }
        if ($id === false) {
            $stats['not_found']++;
            continue;
        }
        $stats['matched_' . $match]++;
        if (!$dryRun) {
            $params = array_intersect_key($row, array_flip([
                'cpf', 'nome', 'email', 'matricula', 'cargo', 'funcao_codigo',
                'empresa_codigo', 'empresa_razao_social', 'estabelecimento_codigo',
                'estabelecimento_nome', 'centro_custo_codigo', 'centro_custo_nome',
                'data_nascimento', 'data_admissao', 'data_vigencia_funcao',
                'data_desligamento', 'horas_mensais', 'tipo_salario', 'sexo',
                'grau_instrucao', 'vinculo_empregaticio',
                'codigo_rescisao', 'nome_rescisao', 'situacao_rh',
            ]));
            $params['setor'] = $row['centro_custo_nome'];
            $params['email_check'] = $row['email'];
            $params['id'] = $id;
            $update->execute($params);
            $stats['updated']++;
        }
    }

    if (!$dryRun) {
        $pdo->commit();
    }
    echo 'Correspondências por CPF: ' . $stats['matched_cpf'] . PHP_EOL;
    echo 'Correspondências legadas por matrícula: ' . $stats['matched_matricula'] . PHP_EOL;
    echo 'Sem usuário correspondente: ' . $stats['not_found'] . PHP_EOL;
    echo 'Linhas inválidas: ' . $stats['invalid'] . PHP_EOL;
    echo $dryRun ? 'Dry-run: nenhuma alteração gravada.' . PHP_EOL : 'Dados cadastrais atualizados: ' . $stats['updated'] . PHP_EOL;
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'Erro: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
