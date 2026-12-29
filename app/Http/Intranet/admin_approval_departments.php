<?php

declare(strict_types=1);

require_once APP_ROOT . '/app/Http/Shared/check_session_timeout.php';
require_once APP_ROOT . '/includes/Authorization.php';
require_once APP_ROOT . '/includes/ApprovalDepartments.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: intranet_login.php');
    exit();
}

$conn = intranetDatabase();
if ($conn->connect_error) {
    http_response_code(500);
    die('Erro ao conectar ao banco de dados.');
}
$conn->set_charset('utf8mb4');

$adminStmt = $conn->prepare('SELECT nivel FROM usuarios WHERE id = ? AND ativo = 1 LIMIT 1');
if (!$adminStmt) {
    http_response_code(500);
    die('Não foi possível validar o administrador.');
}
$sessionUserId = (int)$_SESSION['user_id'];
$adminStmt->bind_param('i', $sessionUserId);
$adminStmt->execute();
$adminUser = $adminStmt->get_result()->fetch_assoc() ?: [];
$adminStmt->close();

if (!canManageApprovalDepartmentAssignments($adminUser)) {
    http_response_code(403);
    $conn->close();
    die('Acesso restrito a administradores do sistema.');
}

header('Location: admin_users.php');
exit();

if (!ensureApprovalDepartmentAccessSchema($conn)) {
    error_log('Approval department administration schema could not be initialized: ' . $conn->error);
    http_response_code(500);
    $conn->close();
    die('Não foi possível inicializar as permissões por departamento.');
}

if (!isset($_SESSION['approval_departments_csrf']) || !is_string($_SESSION['approval_departments_csrf'])) {
    $_SESSION['approval_departments_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['approval_departments_csrf'];
$errorMessage = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrfToken, (string)($_POST['csrf_token'] ?? ''))) {
        $errorMessage = 'Sessão de segurança inválida. Atualize a página e tente novamente.';
    } else {
        $approverId = (int)($_POST['user_id'] ?? 0);
        $approverStmt = $conn->prepare('SELECT id FROM usuarios WHERE id = ? AND ativo = 1 AND nivel = 4 LIMIT 1');
        if (!$approverStmt) {
            $errorMessage = 'Não foi possível validar o supervisor selecionado.';
        } else {
            $approverStmt->bind_param('i', $approverId);
            $approverStmt->execute();
            $approverExists = $approverStmt->get_result()->num_rows > 0;
            $approverStmt->close();

            if (!$approverExists) {
                $errorMessage = 'O usuário selecionado não é um supervisor ativo.';
            } else {
                $departmentsResult = $conn->query('SELECT id FROM departamentos');
                if (!$departmentsResult) {
                    $errorMessage = 'Não foi possível validar os departamentos selecionados.';
                } else {
                    $validDepartmentIds = [];
                    while ($department = $departmentsResult->fetch_assoc()) {
                        $validDepartmentIds[(int)$department['id']] = true;
                    }
                    $departmentsResult->free();
                    $selectedDepartmentIds = array_values(array_unique(array_map(
                        'intval',
                        (array)($_POST['departments'] ?? [])
                    )));
                    $invalidSelection = count(array_filter(
                        $selectedDepartmentIds,
                        static fn(int $id): bool => $id <= 0 || !isset($validDepartmentIds[$id])
                    )) > 0;

                    if ($invalidSelection) {
                        $errorMessage = 'Um ou mais departamentos selecionados são inválidos.';
                    } elseif (!saveApprovalDepartmentAssignments($conn, $approverId, $selectedDepartmentIds)) {
                        error_log('Could not save approval department assignments for user ' . $approverId . ': ' . $conn->error);
                        $errorMessage = 'Não foi possível salvar as permissões. Nenhuma alteração foi confirmada.';
                    } else {
                        $conn->close();
                        header('Location: admin_approval_departments.php?salvo=1');
                        exit();
                    }
                }
            }
        }
    }
}

$departmentsResult = $conn->query('SELECT id, nome FROM departamentos ORDER BY nome');
if (!$departmentsResult) {
    error_log('Could not load departments for approval administration: ' . $conn->error);
    http_response_code(500);
    $conn->close();
    die('Não foi possível carregar a lista de departamentos.');
}
$departments = [];
while ($department = $departmentsResult->fetch_assoc()) {
    $departments[] = $department;
}
$departmentsResult->free();

$supervisorsResult = $conn->query(
    'SELECT u.id, u.nome, u.cargo, u.setor, u.departamento_id,
            d.nome AS departamento_nome
     FROM usuarios u
     LEFT JOIN departamentos d ON d.id = u.departamento_id
     WHERE u.ativo = 1 AND u.nivel = 4
     ORDER BY u.nome'
);
if (!$supervisorsResult) {
    error_log('Could not load supervisors for approval administration: ' . $conn->error);
    http_response_code(500);
    $conn->close();
    die('Não foi possível carregar os supervisores.');
}
$supervisors = [];
while ($supervisor = $supervisorsResult->fetch_assoc()) {
    $supervisor['approved_department_ids'] = loadApprovalDepartmentIds(
        $conn,
        (int)$supervisor['id'],
        [
            'nivel' => 4,
            'department_id' => $supervisor['departamento_id'],
            'departamento_nome' => $supervisor['departamento_nome'],
            'setor' => $supervisor['setor'],
        ]
    );
    $supervisors[] = $supervisor;
}
$supervisorsResult->free();
$conn->close();

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Aprovações por departamento | Administração</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; background: #f3f6fa; color: #172033; font: 15px/1.5 "Segoe UI", Arial, sans-serif; }
        header { padding: 18px max(20px, calc((100% - 1180px) / 2)); background: #014DA1; color: white; display: flex; justify-content: space-between; align-items: center; gap: 16px; }
        header a { color: white; text-decoration: none; font-weight: 600; }
        main { max-width: 1180px; margin: 28px auto; padding: 0 18px 40px; }
        h1 { margin: 0 0 6px; font-size: 28px; }
        .intro { margin: 0 0 20px; color: #526078; }
        .notice, .message { padding: 14px 16px; border-radius: 10px; margin: 16px 0; }
        .notice { background: #eef5ff; border: 1px solid #c9dcf5; }
        .message { background: #eaf8ef; border: 1px solid #b9e2c6; color: #165c2f; }
        .error { background: #fff0ef; border: 1px solid #f1c0bc; color: #8d241b; }
        .supervisor-card { background: white; border: 1px solid #e0e6ef; border-radius: 12px; padding: 18px; margin: 14px 0; box-shadow: 0 2px 8px rgba(20, 45, 80, .04); }
        .supervisor-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; margin-bottom: 12px; }
        .supervisor-head h2 { font-size: 18px; margin: 0; }
        .meta { color: #637087; font-size: 13px; }
        .department-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 8px 14px; }
        label.department { display: flex; gap: 9px; align-items: center; padding: 7px 9px; border-radius: 7px; background: #f8faff; }
        label.department:hover { background: #edf4ff; }
        input[type=checkbox] { width: 17px; height: 17px; accent-color: #014DA1; }
        .actions { display: flex; justify-content: flex-end; margin-top: 14px; }
        button { border: 0; border-radius: 8px; padding: 10px 18px; color: white; background: #014DA1; font-weight: 700; cursor: pointer; }
        button:hover { background: #003b7d; }
        @media (max-width: 640px) { header { align-items: flex-start; flex-direction: column; } main { margin-top: 18px; } .supervisor-head { flex-direction: column; } }
    </style>
</head>
<body>
    <header>
        <strong>Administração · Aprovações</strong>
        <nav><a href="admin_users.php">Usuários</a> &nbsp;·&nbsp; <a href="index.php">Início</a></nav>
    </header>
    <main>
        <h1>Aprovações por departamento</h1>
        <p class="intro">Defina em quais departamentos cada supervisor pode atuar na etapa de aprovação do Supervisor.</p>
        <div class="notice">
            Somente Administradores podem alterar esta configuração. O escopo não concede acesso às etapas de RH ou Administrativo.
            Desmarcar todos os departamentos bloqueia a aprovação de Supervisor daquele usuário.
        </div>
        <?php if (isset($_GET['salvo'])): ?><div class="message" role="status">Permissões salvas com sucesso.</div><?php endif; ?>
        <?php if ($errorMessage !== ''): ?><div class="message error" role="alert"><?php echo h($errorMessage); ?></div><?php endif; ?>
        <?php foreach ($supervisors as $supervisor): ?>
            <section class="supervisor-card">
                <div class="supervisor-head">
                    <div>
                        <h2><?php echo h((string)$supervisor['nome']); ?></h2>
                        <div class="meta"><?php echo h((string)$supervisor['cargo']); ?> · Área cadastrada: <?php echo h((string)($supervisor['departamento_nome'] ?: $supervisor['setor'] ?: 'Não informada')); ?></div>
                    </div>
                </div>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?php echo h($csrfToken); ?>">
                    <input type="hidden" name="user_id" value="<?php echo (int)$supervisor['id']; ?>">
                    <div class="department-grid">
                        <?php foreach ($departments as $department): ?>
                            <?php $departmentId = (int)$department['id']; ?>
                            <label class="department">
                                <input type="checkbox" name="departments[]" value="<?php echo $departmentId; ?>"
                                    <?php echo in_array($departmentId, $supervisor['approved_department_ids'], true) ? 'checked' : ''; ?>>
                                <span><?php echo h((string)$department['nome']); ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <div class="actions"><button type="submit">Salvar departamentos</button></div>
                </form>
            </section>
        <?php endforeach; ?>
        <?php if (!$supervisors): ?><div class="notice">Nenhum supervisor ativo (nível 4) encontrado.</div><?php endif; ?>
    </main>
</body>
</html>
