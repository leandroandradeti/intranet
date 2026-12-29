<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/AppConfig.php';
appLoadEnvFile(dirname(__DIR__) . '/.env');

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function text(string $value): string
{
    $value = trim($value);
    if ($value !== '' && str_starts_with($value, "\xEF\xBB\xBF")) {
        $value = substr($value, 3);
    }
    return trim($value);
}

function normalizeKey(string $value): string
{
    $value = mb_strtolower(text($value), 'UTF-8');
    $value = strtr($value, ['á' => 'a', 'à' => 'a', 'ã' => 'a', 'â' => 'a', 'é' => 'e', 'ê' => 'e', 'í' => 'i', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ú' => 'u', 'ç' => 'c']);
    return preg_replace('/[^a-z0-9]+/', '', $value) ?? '';
}

function readRh(string $path, bool $dismissed): array
{
    $handle = @fopen($path, 'rb');
    if ($handle === false) {
        throw new RuntimeException('Não foi possível abrir um arquivo de origem configurado.');
    }
    fgetcsv($handle, 0, ';');
    $rows = [];
    while (($row = fgetcsv($handle, 0, ';')) !== false) {
        if (count($row) < 19) {
            continue;
        }
        $cpf = preg_replace('/\D+/', '', text($row[2] ?? '')) ?? '';
        $rows[] = [
            'cpf' => $cpf,
            'matricula' => text($row[4] ?? ''),
            'nome' => text($row[5] ?? ''),
            'departamento_rh' => text($row[14] ?? ''),
            'admissao' => text($row[16] ?? ''),
            'desligamento' => text($row[18] ?? ''),
            'situacao' => $dismissed ? 'Demitido' : text($row[28] ?? 'Ativo'),
        ];
    }
    fclose($handle);
    return $rows;
}

function normalizeDepartment(string $value): string
{
    $normalized = normalizeKey($value);
    $map = [
        'producao' => 'producao', 'processoproducao' => 'producao',
        'qualidade' => 'qualidade', 'compras' => 'compras', 'financeiro' => 'financeiro',
        'administrativo' => 'administrativo', 'administracao' => 'administrativo', 'comercial' => 'comercial',
        'recursoshumanos' => 'recursos humanos', 'centrodetreinamento' => 'centro de treinamento',
        'tecnologiadainformacao' => 'tecnologia da informacao', 'segurancadotrabalho' => 'seguranca do trabalho',
        'diretores' => 'diretoria', 'diretoria' => 'diretoria', 'pjm' => 'pjm',
        'ferramentaria' => 'ferramentaria', 'manutencao' => 'manutencao', 'logistica' => 'logistica',
    ];
    foreach ($map as $needle => $department) {
        if (str_contains($normalized, $needle)) {
            return $department;
        }
    }
    return $normalized;
}

function classify(array $rh, ?array $user, bool $dismissed): string
{
    if ($user === null) {
        return $dismissed ? 'NÃO CADASTRADO' : 'NÃO CADASTRADO';
    }
    if ($dismissed && (int)$user['ativo'] === 1) {
        return 'DEVE INATIVAR';
    }
    if (!$dismissed && (int)$user['ativo'] === 0) {
        return 'DIVERGÊNCIA DE STATUS';
    }
    if (normalizeDepartment($rh['departamento_rh']) !== normalizeDepartment((string)($user['departamento'] ?? ''))) {
        return 'DIVERGÊNCIA DE DEPARTAMENTO';
    }
    return 'OK';
}

$activeSourcePath = appEnv('PRIMARY_STAFF_CSV_PATH');
$terminatedSourcePath = appEnv('PRIMARY_TERMINATED_STAFF_CSV_PATH');
foreach ([
    'PRIMARY_STAFF_CSV_PATH' => $activeSourcePath,
    'PRIMARY_TERMINATED_STAFF_CSV_PATH' => $terminatedSourcePath,
] as $setting => $path) {
    if ($path === '' || !is_file($path) || !is_readable($path)) {
        fwrite(STDERR, 'Configure um arquivo legível em ' . $setting . '.' . PHP_EOL);
        exit(1);
    }
}

$dbConfig = intranetDbConfig();
$dsn = sprintf(
    'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
    $dbConfig['host'],
    $dbConfig['port'],
    $dbConfig['database']
);
$pdo = new PDO($dsn, $dbConfig['user'], $dbConfig['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$hasCpf = (bool)$pdo->query("SHOW COLUMNS FROM usuarios LIKE 'cpf'")->fetchColumn();
$users = [];
$cpfSelect = $hasCpf ? 'u.cpf' : 'NULL AS cpf';
$sql = "SELECT u.id,$cpfSelect,u.matricula,u.nome,u.ativo,u.data_criacao,d.nome departamento FROM usuarios u LEFT JOIN departamentos d ON d.id=u.departamento_id";
foreach ($pdo->query($sql) as $user) {
    $lookup = $hasCpf && text((string)($user['cpf'] ?? '')) !== '' ? 'cpf:' . text((string)$user['cpf']) : 'matricula:' . text((string)($user['matricula'] ?? ''));
    if ($lookup !== 'matricula:') {
        $users[$lookup] = $user;
    }
}

$reports = [];
$summary = ['OK' => 0, 'DEVE INATIVAR' => 0, 'NÃO CADASTRADO' => 0, 'DIVERGÊNCIA DE DEPARTAMENTO' => 0, 'DIVERGÊNCIA DE STATUS' => 0, 'DADO INCONSISTENTE' => 0];
$dismissedSummary = ['analyzed' => 0, 'correct' => 0, 'active' => 0, 'missing' => 0, 'other' => 0];
$activeSummary = ['analyzed' => 0, 'matched' => 0, 'missing' => 0, 'inactive' => 0];
$rhLookups = [];
foreach ([
    ['dismissed' => false, 'path' => $activeSourcePath],
    ['dismissed' => true, 'path' => $terminatedSourcePath],
] as $source) {
    $dismissed = $source['dismissed'];
    foreach (readRh($source['path'], $dismissed) as $rh) {
        $user = null;
        foreach (['cpf:' . $rh['cpf'], 'matricula:' . $rh['matricula']] as $lookup) {
            if ($rh['cpf'] !== '' && $lookup === 'cpf:' . $rh['cpf'] && !$hasCpf) {
                continue;
            }
            if (isset($users[$lookup])) {
                $user = $users[$lookup];
                break;
            }
        }
        $result = classify($rh, $user, $dismissed);
        $summary[$result]++;
        $rhLookups['matricula:' . $rh['matricula']] = true;
        if ($dismissed) {
            $dismissedSummary['analyzed']++;
            if ($user === null) {
                $dismissedSummary['missing']++;
            } elseif ((int)$user['ativo'] === 1) {
                $dismissedSummary['active']++;
            } elseif ((int)$user['ativo'] === 0) {
                $dismissedSummary['correct']++;
                if ($result !== 'OK') {
                    $dismissedSummary['other']++;
                }
            } else {
                $dismissedSummary['other']++;
            }
        } else {
            $activeSummary['analyzed']++;
            if ($user === null) {
                $activeSummary['missing']++;
            } elseif ((int)$user['ativo'] === 0) {
                $activeSummary['inactive']++;
            } else {
                $activeSummary['matched']++;
            }
        }
        $reports[] = [
            'origem' => $dismissed ? 'DESLIGADOS' : 'ATIVOS', 'colaborador' => $rh['nome'], 'identificador' => $rh['cpf'] !== '' ? $rh['cpf'] : $rh['matricula'],
            'matricula' => $rh['matricula'], 'departamento_rh' => $rh['departamento_rh'],
            'departamento_sistema' => $user['departamento'] ?? '', 'situacao_rh' => $rh['situacao'],
            'status_sistema' => $user === null ? '' : ((int)$user['ativo'] === 1 ? 'ativo' : 'inativo'),
            'data_criacao' => $user['data_criacao'] ?? '', 'resultado' => $result,
            'admissao' => $rh['admissao'], 'desligamento' => $rh['desligamento'],
        ];
    }
}

$usersWithoutRh = 0;
foreach ($users as $lookup => $user) {
    if (!isset($rhLookups['matricula:' . text((string)$user['matricula'])])) {
        $usersWithoutRh++;
    }
}

$outputDirectory = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'private';
if (!is_dir($outputDirectory) || !is_writable($outputDirectory)) {
    fwrite(STDERR, 'O diretório privado de relatórios não está disponível.' . PHP_EOL);
    exit(1);
}
$output = $outputDirectory . DIRECTORY_SEPARATOR . 'employee_validation_' . date('Ymd_His') . '.csv';
$handle = fopen($output, 'wb');
fputcsv($handle, array_keys($reports[0]), ';');
foreach ($reports as $report) {
    fputcsv($handle, $report, ';');
}
fclose($handle);

echo 'Modo de identificação: ' . ($hasCpf ? 'CPF' : 'matrícula (CPF ausente em usuarios)') . PHP_EOL;
echo '--- DESLIGADOS ---' . PHP_EOL;
echo 'Total analisado: ' . $dismissedSummary['analyzed'] . PHP_EOL;
echo 'Corretamente inativados: ' . $dismissedSummary['correct'] . PHP_EOL;
echo 'Ativos indevidamente: ' . $dismissedSummary['active'] . PHP_EOL;
echo 'Sem usuário correspondente: ' . $dismissedSummary['missing'] . PHP_EOL;
echo 'Outras inconsistências: ' . $dismissedSummary['other'] . PHP_EOL;
echo '--- ATIVOS ---' . PHP_EOL;
echo 'Total analisado: ' . $activeSummary['analyzed'] . PHP_EOL;
echo 'Com usuário ativo: ' . $activeSummary['matched'] . PHP_EOL;
echo 'Sem usuário correspondente: ' . $activeSummary['missing'] . PHP_EOL;
echo 'Com usuário inativo: ' . $activeSummary['inactive'] . PHP_EOL;
echo 'Usuários sem correspondente em nenhum CSV: ' . $usersWithoutRh . PHP_EOL;
echo '--- GERAL ---' . PHP_EOL;
echo 'Divergência de departamento: ' . $summary['DIVERGÊNCIA DE DEPARTAMENTO'] . PHP_EOL;
echo 'Divergência de status: ' . $summary['DIVERGÊNCIA DE STATUS'] . PHP_EOL;
echo 'Relatório detalhado: ' . $output . PHP_EOL;