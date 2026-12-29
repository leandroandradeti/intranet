<?php

declare(strict_types=1);

/**
 * Classifies a user using the current access level.
 * System administrators remain a separate role from level 7 Administrative.
 *
 * @return array{admin: bool, rh: bool, supervisor: bool, administrativo: bool}
 */
function approvalRoles(array $user): array
{
    $level = (int)($user['nivel'] ?? 0);
    $isAdmin = $level === 5;
    $isAdministrative = !$isAdmin && $level === 7;
    $isRh = !$isAdmin && !$isAdministrative && !isRequestInternRole($user) && ($level === 6 || isRequestHrRole($user));
    $isSupervisor = $level === 4;

    return [
        'admin' => $isAdmin,
        'rh' => $isRh,
        'supervisor' => $isSupervisor,
        'administrativo' => $isAdministrative,
    ];
}

function isRequestInternRole(array $user): bool
{
    $cargo = trim((string)($user['cargo'] ?? ''));
    $cargo = strtr($cargo, [
        'Á' => 'a', 'À' => 'a', 'Â' => 'a', 'Ã' => 'a', 'Ä' => 'a',
        'É' => 'e', 'È' => 'e', 'Ê' => 'e', 'Ë' => 'e',
        'Í' => 'i', 'Ì' => 'i', 'Î' => 'i', 'Ï' => 'i',
        'Ó' => 'o', 'Ò' => 'o', 'Ô' => 'o', 'Õ' => 'o', 'Ö' => 'o',
        'Ú' => 'u', 'Ù' => 'u', 'Û' => 'u', 'Ü' => 'u',
        'Ç' => 'c',
        'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a',
        'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
        'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
        'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
        'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
        'ç' => 'c',
    ]);
    $cargo = strtolower($cargo);

    return preg_match('/\b(?:estagiari[oa]s?|aprendiz(?:es)?|interns?|trainees?)\b/', $cargo) === 1;
}

function isRequestLeaderRole(array $user): bool
{
    $cargo = trim((string)($user['cargo'] ?? ''));
    $cargo = strtr($cargo, [
        'Á' => 'a', 'À' => 'a', 'Â' => 'a', 'Ã' => 'a', 'Ä' => 'a',
        'É' => 'e', 'È' => 'e', 'Ê' => 'e', 'Ë' => 'e',
        'Í' => 'i', 'Ì' => 'i', 'Î' => 'i', 'Ï' => 'i',
        'Ó' => 'o', 'Ò' => 'o', 'Ô' => 'o', 'Õ' => 'o', 'Ö' => 'o',
        'Ú' => 'u', 'Ù' => 'u', 'Û' => 'u', 'Ü' => 'u',
        'Ç' => 'c',
        'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a',
        'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
        'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
        'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
        'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
        'ç' => 'c',
    ]);
    $cargo = strtolower($cargo);

    return preg_match('/\b(?:sub\s+)?lider\b/', $cargo) === 1;
}

function isRequestLogisticsLeader(array $user): bool
{
    $department = strtolower(trim((string)($user['departamento_nome'] ?? '')));
    $department = strtr($department, [
        'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a',
        'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
        'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
        'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
        'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
        'ç' => 'c',
    ]);

    $cargo = strtolower(trim((string)($user['cargo'] ?? '')));
    $cargo = strtr($cargo, [
        'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a',
        'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
        'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
        'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
        'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
        'ç' => 'c',
    ]);
    $isAreaDepartment = in_array($department, ['recebimento', 'expedicao'], true);

    return isRequestLeaderRole($user)
        && (preg_match('/\blogistica\b/', $department) === 1 || $isAreaDepartment)
        && (
            strpos($cargo, 'recebimento') !== false
            || strpos($cargo, 'expedicao') !== false
            || ($isAreaDepartment && strpos($cargo, 'logistica') !== false)
        );
}

function requestEmployeeLogisticsArea(array $employee): ?string
{
    $cargo = strtolower(trim((string)($employee['cargo'] ?? '')));
    $cargo = strtr($cargo, [
        'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a',
        'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
        'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
        'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
        'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
        'ç' => 'c',
    ]);
    $sector = strtolower(trim((string)($employee['setor'] ?? '')));
    $sector = strtr($sector, [
        'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a',
        'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
        'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
        'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
        'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
        'ç' => 'c',
    ]);
    $hasReceiving = strpos($cargo, 'recebimento') !== false
        || preg_match('/\brecebimento\b/', $sector) === 1;
    $hasExpedition = strpos($cargo, 'expedicao') !== false
        || preg_match('/\bexpedicao\b/', $sector) === 1;

    if ($hasReceiving && $hasExpedition) {
        return null;
    }
    if ($hasReceiving || $hasExpedition) {
        return $hasReceiving ? 'recebimento' : 'expedicao';
    }

    if (preg_match('/\s-\s*r(?:\s*\|.*)?$/', $sector) === 1) {
        return 'recebimento';
    }
    if (preg_match('/\s-\s*l(?:\s*\|.*)?$/', $sector) === 1) {
        return 'expedicao';
    }

    $department = strtolower(trim((string)($employee['departamento_nome'] ?? '')));
    $department = strtr($department, [
        'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a',
        'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
        'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
        'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
        'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
        'ç' => 'c',
    ]);
    if ($department === 'recebimento' || $department === 'expedicao') {
        return $department;
    }

    return null;
}

function canSelectRequestEmployeeLogisticsArea(
    array $employee,
    ?string $requiredArea,
    bool $restrictToLogisticsArea
): bool {
    if (!$restrictToLogisticsArea) {
        return true;
    }

    return in_array($requiredArea, ['recebimento', 'expedicao'], true)
        && requestEmployeeLogisticsArea($employee) === $requiredArea;
}

function isRequestHrRole(array $user): bool
{
    if (isRequestInternRole($user)) {
        return false;
    }

    $cargo = strtolower(trim((string)($user['cargo'] ?? '')));
    $cargo = strtr($cargo, [
        'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a',
        'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
        'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
        'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
        'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
        'ç' => 'c',
    ]);

    return preg_match('/\b(?:rh|dho)\b|recursos\s+humanos/', $cargo) === 1;
}

function isRequestOperatorRole(array $user): bool
{
    if (isRequestLeaderRole($user)) {
        return false;
    }

    return preg_match('/\boperador(?:a)?\b/i', (string)($user['cargo'] ?? '')) === 1;
}

function canAddMultipleRequestEmployees(array $user, string $requestType, bool $canCreate): bool
{
    if (!$canCreate) {
        return false;
    }

    if ($requestType === 'horas_extras') {
        return true;
    }

    return approvalRoles($user)['admin'] || isRequestLeaderRole($user);
}

function canSelectRequestEmployeeDepartment(int $employeeDepartmentId, int $allowedDepartmentId, bool $canSelectAcrossDepartments = false): bool
{
    return $canSelectAcrossDepartments
        || ($allowedDepartmentId > 0 && $employeeDepartmentId === $allowedDepartmentId);
}

function userHasModuleAccess(array $user, string $module, bool $defaultAccess): bool
{
    $permissions = $user['permissions'] ?? [];
    if (is_string($permissions)) {
        $permissions = json_decode($permissions, true);
    }

    if (!is_array($permissions) || !isset($permissions[$module]) || !is_array($permissions[$module]) || !array_key_exists('access', $permissions[$module])) {
        return $defaultAccess;
    }

    return in_array($permissions[$module]['access'], [true, 1, '1'], true);
}

function defaultRhModulePermissionsForLevel(int $level): array
{
    if (in_array($level, [4, 5], true)) {
        $actions = ['access' => '1', 'create' => '1', 'approve' => '1', 'cancel' => '1'];
    } elseif (in_array($level, [6, 7], true)) {
        $actions = ['access' => '1', 'create' => '1'];
    } elseif (in_array($level, [2, 3], true)) {
        $actions = ['access' => '1', 'create' => '1'];
    } else {
        $actions = ['access' => '1'];
    }

    return array_fill_keys(
        ['horas_extras', 'justificativa', 'troca_turno', 'servico_externo'],
        $actions
    );
}

function defaultRhModulePermissionsForUser(int $level, string $sector, string $cargo, string $department = ''): array
{
    $permissions = defaultRhModulePermissionsForLevel($level);
    $role = ['cargo' => $cargo];
    if ($level !== 5 && ($level === 6 || isRequestHrRole($role))) {
        foreach ($permissions as &$actions) {
            if (array_key_exists('approve', $actions)) {
                $actions['approve'] = '0';
            }
            if (array_key_exists('cancel', $actions)) {
                $actions['cancel'] = '0';
            }
        }
        unset($actions);
    }

    if ($level === 1 || isRequestLeaderRole($role)) {
        foreach ($permissions as &$actions) {
            $actions['create'] = '1';
        }
        unset($actions);
    }

    if ($level !== 5 && isRequestOperatorRole($role)) {
        foreach ($permissions as &$actions) {
            $actions['create'] = '0';
        }
        unset($actions);
    }

    if (isRequestOperatorRole($role)) {
        foreach (['justificativa', 'troca_turno'] as $module) {
            $permissions[$module]['create'] = '1';
        }
    }

    if ($level !== 5 && isRequestLeaderRole($role)) {
        foreach ($permissions as &$actions) {
            if (array_key_exists('approve', $actions)) {
                $actions['approve'] = '0';
            }
            if (array_key_exists('cancel', $actions)) {
                $actions['cancel'] = '0';
            }
        }
        unset($actions);
    }

    return $permissions;
}

function applyDefaultRhModulePermissions(array $permissions, int $level, string $sector = '', string $cargo = '', string $department = ''): array
{
    return array_replace_recursive(defaultRhModulePermissionsForUser($level, $sector, $cargo, $department), $permissions);
}

function canAccessUserAdministration(array $user): bool
{
    return userHasModuleAccess($user, 'admin_users', false);
}

function canManageApprovalDepartmentAssignments(array $user): bool
{
    return (int)($user['nivel'] ?? 0) === 5
        && userHasModuleAccess($user, 'admin_users', true);
}

function isApprovalDepartmentAssignmentTarget(array $user): bool
{
    if (in_array((int)($user['nivel'] ?? 0), [4, 6, 7], true)) {
        return true;
    }

    if ((int)($user['nivel'] ?? 0) === 5) {
        return true;
    }

    foreach (['departamento_nome', 'setor', 'cargo'] as $field) {
        if (stripos((string)($user[$field] ?? ''), 'diretor') !== false) {
            return true;
        }
    }

    $permissions = $user['permissions'] ?? [];
    if (is_string($permissions)) {
        $permissions = json_decode($permissions, true);
    }
    if (!is_array($permissions)) {
        return false;
    }

    foreach (['horas_extras', 'justificativa', 'troca_turno', 'servico_externo'] as $module) {
        if (in_array($permissions[$module]['approve'] ?? null, [true, 1, '1'], true)) {
            return true;
        }
    }

    return false;
}

function isAdministrativeApprovalDepartment(array $user): bool
{
    $departmentCode = strtoupper(trim((string)($user['departamento_codigo'] ?? '')));
    $departmentName = (string)($user['departamento_nome'] ?? '');
    $sector = (string)($user['setor'] ?? '');

    return in_array($departmentCode, ['ADM', 'ADMINISTRATIVO'], true)
        || stripos($departmentName, 'administrativo') !== false
        || stripos($departmentName, 'administracao') !== false
        || stripos($sector, 'administrativo') !== false
        || stripos($sector, 'administracao') !== false;
}

function canAccessApprovalCenter(array $user): bool
{
    $roles = approvalRoles($user);
    $defaultAccess = $roles['admin']
        || $roles['rh']
        || $roles['administrativo']
        || ($roles['supervisor'] && !isRequestLeaderRole($user));

    return userHasModuleAccess($user, 'central', $defaultAccess);
}

function canAccessRequestReports(array $user): bool
{
    $roles = approvalRoles($user);
    $defaultAccess = $roles['admin']
        || $roles['rh']
        || $roles['administrativo']
        || ($roles['supervisor'] && !isRequestLeaderRole($user));

    return userHasModuleAccess($user, 'relatorios', $defaultAccess);
}

/**
 * Returns the data scope for a request report after module access is granted.
 *
 * @return array{type: 'all'|'departments'|'requester'|'employee_or_requester'|'administrative', ids?: list<int>, user_id?: int}
 */
function requestReportScope(array $user, int $userId, array $approvedDepartmentIds): array
{
    $roles = approvalRoles($user);
    if ($roles['admin'] || $roles['rh'] || isRequestHrRole($user)) {
        return ['type' => 'all'];
    }

    if ($roles['supervisor'] && !isRequestLeaderRole($user)) {
        $departmentIds = array_values(array_unique(array_filter(
            array_map('intval', $approvedDepartmentIds),
            static fn(int $departmentId): bool => $departmentId > 0
        )));
        return ['type' => 'departments', 'ids' => $departmentIds];
    }

    return [
        'type' => isRequestOperatorRole($user) ? 'employee_or_requester' : 'requester',
        'user_id' => $userId,
    ];
}

function requestAreaDataScope(array $user, int $userId, array $approvedDepartmentIds): array
{
    if (approvalRoles($user)['administrativo']) {
        return ['type' => 'administrative'];
    }

    return requestReportScope($user, $userId, $approvedDepartmentIds);
}

function requestDataScopeCondition(array $scope, int $userId, string $alias, ?string $requestType = null): string
{
    $userId = max(0, $userId);
    if ($scope['type'] === 'all') {
        return '1=1';
    }

    if ($scope['type'] === 'departments') {
        $departmentIds = array_values(array_unique(array_filter(
            array_map('intval', $scope['ids'] ?? []),
            static fn(int $departmentId): bool => $departmentId > 0
        )));

        return $departmentIds
            ? $alias . '.departamento_id IN (' . implode(',', $departmentIds) . ')'
            : '1=0';
    }

    if ($scope['type'] === 'administrative') {
        return match ($requestType) {
            'horas_extras' => '(COALESCE(' . $alias . '.lanche, 0) = 1 OR COALESCE(' . $alias . '.taxi, 0) = 1)',
            'troca_turno' => '1=0',
            'servico_externo' => '1=0',
            default => '1=0',
        };
    }

    if ($scope['type'] === 'employee_or_requester') {
        return 'COALESCE(' . $alias . '.funcionario_id, ' . $alias . '.user_id) = ' . $userId;
    }

    return $alias . '.user_id = ' . $userId;
}

/**
 * Checks whether a user may act on the requested approval step.
 * The caller must still validate that the record currently has this step.
 */
function normalizeApprovalStatusValue(string $status): string
{
    $normalized = strtolower(trim($status));
    if ($normalized === '') {
        return '';
    }
    if ($normalized === 'pende') {
        return 'pendente_supervisor';
    }

    if (str_contains($normalized, 'pendente') && str_contains($normalized, 'supervisor')) {
        return 'pendente_supervisor';
    }

    if (str_contains($normalized, 'pendente') && str_contains($normalized, 'rh')) {
        return 'pendente_rh';
    }

    if (str_contains($normalized, 'pendente') && str_contains($normalized, 'admin')) {
        return 'pendente_administrativo';
    }

    if (str_contains($normalized, 'pendente')) {
        return 'pendente_supervisor';
    }

    if ($normalized === 'aprovado_supervisor') {
        return 'pendente_rh';
    }

    if (str_contains($normalized, 'aprovado') && str_contains($normalized, 'rh')) {
        return 'aprovado_rh';
    }

    if (str_contains($normalized, 'aprovado')) {
        return 'aprovado';
    }

    if (str_contains($normalized, 'rejeit')) {
        return 'rejeitado';
    }

    if (str_contains($normalized, 'cancel')) {
        return 'cancelado';
    }

    return $normalized;
}

function canApproveStep(array $user, string $step): bool
{
    $roles = approvalRoles($user);
    $normalizedStep = normalizeApprovalStatusValue($step);

    if ($roles['admin']) {
        return in_array($normalizedStep, [
            'pendente_supervisor',
            'pendente_administrativo',
        ], true);
    }
    $roleCanApproveStep = match ($normalizedStep) {
        'pendente_administrativo' => $roles['administrativo'],
        'pendente_rh' => false,
        'pendente_supervisor', 'pendente' => $roles['supervisor'],
        default => false,
    };
    if (!$roleCanApproveStep) {
        return false;
    }

    foreach (['horas_extras', 'justificativa', 'troca_turno', 'servico_externo'] as $module) {
        if (userCanApproveModule($user, $module)) {
            return true;
        }
    }

    return false;
}

function userCanApproveModule(array $user, string $module): bool
{
    $permissions = $user['permissions'] ?? [];
    if (is_string($permissions)) {
        $permissions = json_decode($permissions, true);
    }

    if (is_array($permissions)
        && isset($permissions[$module])
        && is_array($permissions[$module])
        && array_key_exists('approve', $permissions[$module])) {
        return in_array($permissions[$module]['approve'], [true, 1, '1'], true);
    }

    return false;
}

function evaluateApprovalRequestStep(
    array $user,
    string $step,
    string $requestType,
    int $departmentId,
    array $approvalStages,
    array $approvedDepartmentIds
): array {
    $roles = approvalRoles($user);
    $stage = match (normalizeApprovalStatusValue($step)) {
        'pendente_supervisor' => 'supervisor',
        'pendente_rh' => 'rh',
        'pendente_administrativo' => 'administrativo',
        default => '',
    };
    $module = match ($requestType) {
        'horas_extras' => 'horas_extras',
        'justificativa' => 'justificativa',
        'troca_turno' => 'troca_turno',
        'servico_externo' => 'servico_externo',
        default => '',
    };
    $modulePermission = $module !== '' && userCanApproveModule($user, $module);
    $departmentAuthorized = $departmentId > 0
        && in_array($departmentId, array_map('intval', $approvedDepartmentIds), true);
    $roleAuthorized = match ($stage) {
        'supervisor' => $roles['supervisor'] || $roles['admin'],
        'administrativo' => $roles['administrativo'] || $roles['admin'],
        default => false,
    };

    $reason = 'allowed';
    if ((int)($user['ativo'] ?? 1) !== 1) {
        $reason = 'user_inactive';
    } elseif ($stage === '' || $module === '') {
        $reason = 'unsupported_request_type_or_stage';
    } elseif (!in_array($stage, $approvalStages, true)) {
        $reason = 'approval_stage_not_enabled';
    } elseif (!$roleAuthorized) {
        $reason = 'profile_not_authorized_for_stage';
    } elseif (!$modulePermission) {
        $reason = 'module_approval_permission_missing';
    } elseif ($stage === 'supervisor' && !$departmentAuthorized) {
        $reason = 'department_not_authorized';
    }

    return [
        'allowed' => $reason === 'allowed',
        'reason' => $reason,
        'stage' => $stage,
        'module' => $module,
        'module_permission' => $modulePermission,
        'stage_enabled' => $stage !== '' && in_array($stage, $approvalStages, true),
        'role_authorized' => $roleAuthorized,
        'department_authorized' => $departmentAuthorized,
    ];
}

function logApprovalRequestAuthorization(
    array $user,
    int $requestId,
    int $departmentId,
    array $decision
): void {
    $event = [
        'event' => 'approval.authorization',
        'outcome' => !empty($decision['allowed']) ? 'allowed' : 'denied',
        'user_id' => (int)($user['id'] ?? 0),
        'profile_level' => (int)($user['nivel'] ?? 0),
        'request_id' => $requestId,
        'request_department_id' => $departmentId,
        'module' => (string)($decision['module'] ?? ''),
        'stage' => (string)($decision['stage'] ?? ''),
        'module_approval_permission' => (bool)($decision['module_permission'] ?? false),
        'stage_enabled' => (bool)($decision['stage_enabled'] ?? false),
        'role_authorized' => (bool)($decision['role_authorized'] ?? false),
        'department_authorized' => (bool)($decision['department_authorized'] ?? false),
        'rule' => 'active_profile_stage_module_and_department_scope',
        'reason' => (string)($decision['reason'] ?? 'unknown'),
    ];
    error_log('approval.authorization ' . json_encode($event, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
}

function canApproveRequestStep(
    array $user,
    string $step,
    string $requestType,
    int $departmentId,
    array $approvalStages,
    array $approvedDepartmentIds,
    ?int $requestId = null
): bool {
    $decision = evaluateApprovalRequestStep(
        $user,
        $step,
        $requestType,
        $departmentId,
        $approvalStages,
        $approvedDepartmentIds
    );
    if ($requestId !== null) {
        logApprovalRequestAuthorization($user, $requestId, $departmentId, $decision);
    }

    return $decision['allowed'];
}

function canManageAdministrativeWriteOff(array $user): bool
{
    $roles = approvalRoles($user);

    return $roles['admin'] || $roles['administrativo'];
}

function isApprovalSelfRequest(array $request, int $approverId): bool
{
    if ($approverId <= 0) {
        return true;
    }

    foreach (['user_id', 'funcionario_id'] as $ownerField) {
        $ownerId = (int)($request[$ownerField] ?? 0);
        if ($ownerId > 0 && $ownerId === $approverId) {
            return true;
        }
    }

    return false;
}

function canApproveStepForDepartment(array $user, string $step, int $departmentId, array $approvedDepartmentIds): bool
{
    $normalizedStep = normalizeApprovalStatusValue($step);
    if ($normalizedStep !== 'pendente_supervisor') {
        return canApproveStep($user, $step);
    }

    $roles = approvalRoles($user);
    if ($roles['admin']) {
        return true;
    }

    return canApproveStep($user, $step)
        && $departmentId > 0
        && in_array($departmentId, array_map('intval', $approvedDepartmentIds), true);
}

function pendingApprovalStatusesForStages(array $approvalStages): array
{
    $statuses = [];
    if (in_array('supervisor', $approvalStages, true)) {
        $statuses[] = 'pendente_supervisor';
    }
    if (in_array('administrativo', $approvalStages, true)) {
        $statuses[] = 'pendente_administrativo';
    }

    return $statuses;
}

function canAccessApprovalStage(array $user, string $step, array $approvalStages): bool
{
    $stage = match (normalizeApprovalStatusValue($step)) {
        'pendente_supervisor' => 'supervisor',
        'pendente_rh' => 'rh',
        'pendente_administrativo' => 'administrativo',
        default => '',
    };

    return $stage !== '' && $stage !== 'rh' && in_array($stage, $approvalStages, true);
}

function canViewApprovalRequestStep(array $user, string $step, int $departmentId, array $approvalStages, array $approvedDepartmentIds): bool
{
    $stage = match (normalizeApprovalStatusValue($step)) {
        'pendente_supervisor' => 'supervisor',
        'pendente_rh' => 'rh',
        default => '',
    };
    if ($stage === '' || $stage === 'rh' || !in_array($stage, $approvalStages, true)) {
        return false;
    }

    if ($stage !== 'supervisor') {
        return true;
    }

    return approvalRoles($user)['admin']
        || ($departmentId > 0 && in_array($departmentId, array_map('intval', $approvedDepartmentIds), true));
}

/**
 * Defines which stages should remain visible in the central approval queue for a user.
 * Requests should disappear from the current area as soon as they advance to the next stage.
 */
function pendingApprovalStatusesForUser(array $user): array
{
    $roles = approvalRoles($user);

    if ($roles['admin']) {
        return ['pendente_supervisor', 'pendente_administrativo'];
    }

    $statuses = [];
    if ($roles['supervisor']) {
        $statuses[] = 'pendente_supervisor';
    }
    if ($roles['administrativo']) {
        $statuses[] = 'pendente_administrativo';
    }

    return $statuses;
}
