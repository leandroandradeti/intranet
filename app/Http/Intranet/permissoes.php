<?php
/**
 * Sistema de Permissões Unificado
 * Níveis de Acesso:
 * 1 = Usuário (acesso somente leitura)
 * 2 = Funcionário (pode criar registros)
 * 3 = Líder (pode criar e gerenciar seu setor)
 * 4 = Supervisor (pode criar, gerenciar e aprovar/rejeitar)
 * 5 = Administrador (acesso total / administrar)
 * 6 = RH (mesmos acessos do Supervisor)
 * 7 = Administrativo (processamento operacional na Central)
 */

/**
 * Retorna o nome do nível de permissão
 */
function getNivelNome($nivel)
{
    switch ((int)$nivel) {
        case 5:
            return 'Administrador';
        case 4:
            return 'Supervisor';
        case 6:
            return 'RH';
        case 7:
            return 'Administrativo';
        case 3:
            return 'Líder';
        case 2:
            return 'Funcionário';
        default:
            return 'Usuário';
    }
}

/**
 * Retorna o ícone do nível
 */
function getNivelIcone($nivel)
{
    switch ((int)$nivel) {
        case 5:
            return "👨‍💼";  // Admin
        case 4:
            return "⚖️";    // Supervisor
        case 7:
            return "🗂️";    // Administrativo
        case 3:
            return "👷";    // Líder
        case 2:
            return "👤";    // Funcionário
        default:
            return "👤";    // Usuário
    }
}

/**
 * Retorna uma descrição do nível
 */
function getNivelDescricao($nivel)
{
    switch ((int)$nivel) {
        case 5:
            return 'Acesso total / administrar';
        case 4:
        case 6:
            return 'Pode criar, gerenciar e aprovar/rejeitar solicitações';
        case 3:
            return 'Pode criar e gerenciar seu setor';
        case 2:
            return 'Pode criar registros';
        default:
            return 'Acesso somente leitura';
    }
}

// ============== FUNÇÕES DE VERIFICAÇÃO ==============

/**
 * Verifica se o usuário pode acessar (todos menos nível 0)
 */
function canAccess($nivel = null)
{
    $nivel = $nivel ?? ($_SESSION['nivel'] ?? 1);
    return (int)$nivel >= 1;
}

/**
 * Verifica se o usuário pode criar registros
 * Funcionário (2), Líder (3), Supervisor (4) e Admin (5)
 */
function canCreate($nivel = null)
{
    $nivel = $nivel ?? ($_SESSION['nivel'] ?? 1);
    return (int)$nivel >= 2;
}

/**
 * Verifica se o usuário pode aprovar/rejeitar registros
 * Supervisor (4) e Administrador (5)
 */
function canApprove($nivel = null)
{
    $nivel = $nivel ?? ($_SESSION['nivel'] ?? 1);
    return (int)$nivel >= 4;
}

/**
 * Verifica se o usuário é um Líder de Departamento
 * Nível 3
 */
function isLider($nivel = null)
{
    $nivel = $nivel ?? ($_SESSION['nivel'] ?? 1);
    return (int)$nivel === 3;
}

/**
 * Verifica se o usuário é um Supervisor
 * Nível 4
 */
function isSupervisor($nivel = null)
{
    $nivel = $nivel ?? ($_SESSION['nivel'] ?? 1);
    return (int)$nivel === 4;
}

/**
 * Verifica se o usuário é um Administrador
 * Nível 5
 */
function isAdmin($nivel = null)
{
    $nivel = $nivel ?? ($_SESSION['nivel'] ?? 1);
    return (int)$nivel === 5;
}

/**
 * Verifica se o usuário pode gerenciar usuários (Supervisor e Administrador)
 */
function canManageUsers($nivel = null)
{
    $nivel = $nivel ?? ($_SESSION['nivel'] ?? 1);
    return (int)$nivel >= 4;
}

/**
 * Verifica se o usuário pode editar um registro de outro usuário
 * Apenas Supervisor e Administrador
 */
function canEditOthers($nivel = null)
{
    $nivel = $nivel ?? ($_SESSION['nivel'] ?? 1);
    return (int)$nivel >= 4;
}

/**
 * Verifica se o usuário pertence ao setor e tem permissão para criar
 */
function canCreateForDepartment($user_departamento_id, $current_departamento_id, $user_nivel = null)
{
    $user_nivel = $user_nivel ?? ($_SESSION['nivel'] ?? 1);
    
    // Admin pode tudo
    if ((int)$user_nivel === 5) {
        return true;
    }
    
    // Supervisor pode criar para seu setor
    if (in_array((int)$user_nivel, [4, 6], true) && (int)$user_departamento_id === (int)$current_departamento_id) {
        return true;
    }
    
    // Líder pode criar para seu setor
    if ((int)$user_nivel === 3 && (int)$user_departamento_id === (int)$current_departamento_id) {
        return true;
    }
    
    // Funcionário pode criar para seu setor
    if ((int)$user_nivel === 2 && (int)$user_departamento_id === (int)$current_departamento_id) {
        return true;
    }
    
    return false;
}

/**
 * Retorna a string de permissão para uso em mensagens
 */
function getPermissionMessage($nivel = null)
{
    $nivel = $nivel ?? ($_SESSION['nivel'] ?? 1);
    $nivel = (int)$nivel;
    
    $can = [];
    if ($nivel >= 1) $can[] = 'Acessar';
    if ($nivel >= 2) $can[] = 'Criar';
    if ($nivel >= 3) $can[] = 'Gerenciar seu setor';
    if ($nivel >= 4) $can[] = 'Aprovar';
    if ($nivel >= 5) $can[] = 'Administrar';
    
    return implode(', ', $can);
}

/**
 * Valida se o usuário tem permissão para acessar uma ação
 * Lança exceção se não tiver permissão
 */
function requirePermission($required_level, $message = 'Acesso negado')
{
    $user_nivel = $_SESSION['nivel'] ?? 1;
    
    if ((int)$user_nivel < (int)$required_level) {
        http_response_code(403);
        die(json_encode(['erro' => $message, 'codigo' => 403]));
    }
}

/**
 * Redirecionada para login se não estiver autenticado com permissão
 */
function requireMinLevel($required_level)
{
    if (!isset($_SESSION['user_id']) || !isset($_SESSION['nivel'])) {
        header('Location: intranet_login.php');
        exit();
    }
    
    if ((int)$_SESSION['nivel'] < (int)$required_level) {
        header('Location: index.php');
        exit();
    }
}

?>
