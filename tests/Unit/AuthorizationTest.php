<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/Authorization.php';

use PHPUnit\Framework\TestCase;

final class AuthorizationTest extends TestCase
{
    public function testAdministrativeUserMayApproveOnlyAdministrativeStep(): void
    {
        $user = ['nivel' => 7, 'permissions' => ['horas_extras' => ['approve' => '1']]];

        self::assertTrue(canApproveStep($user, 'pendente_admin'));
        self::assertFalse(canApproveStep($user, 'pendente_rh'));
        self::assertFalse(canApproveStep($user, 'pendente_supervisor'));
    }

    public function testOnlySystemAdministratorCanManageApprovalDepartmentAssignments(): void
    {
        self::assertTrue(canManageApprovalDepartmentAssignments(['nivel' => 5]));
        self::assertFalse(canManageApprovalDepartmentAssignments(['nivel' => 5, 'permissions' => ['admin_users' => ['access' => '0']]]));
        self::assertFalse(canManageApprovalDepartmentAssignments(['nivel' => 4]));
        self::assertFalse(canManageApprovalDepartmentAssignments(['nivel' => 2, 'permissions' => ['admin_users' => ['access' => '1']]]));
    }

    public function testApprovalConfigurationTargetIncludesSupervisorsRhAdministrativeAndDirectors(): void
    {
        self::assertTrue(isApprovalDepartmentAssignmentTarget(['nivel' => 4]));
        self::assertTrue(isApprovalDepartmentAssignmentTarget(['nivel' => 2, 'cargo' => 'DIRETOR FINANCEIRO']));
        self::assertTrue(isApprovalDepartmentAssignmentTarget(['nivel' => 2, 'departamento_nome' => 'Diretoria']));
        self::assertFalse(isApprovalDepartmentAssignmentTarget(['nivel' => 3, 'departamento_nome' => 'Produção']));
        self::assertTrue(isApprovalDepartmentAssignmentTarget(['nivel' => 5, 'departamento_nome' => 'Diretoria']));
        self::assertTrue(isApprovalDepartmentAssignmentTarget(['nivel' => 6]));
        self::assertTrue(isApprovalDepartmentAssignmentTarget(['nivel' => 7]));
    }

    public function testAdministrativeDepartmentDoesNotGrantApprovalRoleToOrdinaryUser(): void
    {
        $user = ['nivel' => 2, 'departamento_codigo' => 'ADM', 'departamento_nome' => 'Administrativo'];

        self::assertFalse(canAccessApprovalCenter($user));
        self::assertFalse(canApproveStep($user, 'pendente_administrativo'));
        self::assertFalse(canApproveStep($user, 'pendente_rh'));
        self::assertFalse(canApproveStep($user, 'pendente_supervisor'));
    }

    public function testAdministrativeDepartmentApprovalCenterAccessCanBeExplicitlyDenied(): void
    {
        $user = [
            'nivel' => 2,
            'departamento_codigo' => 'ADM',
            'permissions' => ['central' => ['access' => '0']],
        ];

        self::assertFalse(canAccessApprovalCenter($user));
    }

    public function testRhAndAdministrativeProfilesGetApprovalCenterAccessByDefault(): void
    {
        self::assertTrue(approvalRoles(['nivel' => 7])['administrativo']);
        self::assertTrue(canAccessApprovalCenter(['nivel' => 7]));
        self::assertTrue(canAccessApprovalCenter(['nivel' => 6]));
        self::assertTrue(canAccessApprovalCenter(['nivel' => 4]));
        self::assertTrue(canAccessApprovalCenter(['nivel' => 5]));
        self::assertFalse(canAccessApprovalCenter(['nivel' => 6, 'permissions' => ['central' => ['access' => '0']]]));
        self::assertTrue(canAccessApprovalCenter(['permissions' => ['central' => ['access' => '1']]]));
        self::assertFalse(canAccessRequestReports(['nivel' => 7, 'permissions' => ['relatorios' => ['access' => '0']]]));
    }

    public function testOnlyAdministrativeRolesCanPerformReportWriteOffWithoutApprovalStage(): void
    {
        self::assertTrue(canManageAdministrativeWriteOff(['nivel' => 5]));
        self::assertTrue(canManageAdministrativeWriteOff(['nivel' => 7]));
        self::assertFalse(canManageAdministrativeWriteOff(['nivel' => 6]));
        self::assertFalse(canManageAdministrativeWriteOff(['nivel' => 4]));
        self::assertFalse(canManageAdministrativeWriteOff(['nivel' => 2]));
    }

    public function testSupervisorProfileCanApproveEvenWhenJobTitleIsInHumanResources(): void
    {
        $rhCoordinator = [
            'nivel' => 4,
            'cargo' => 'COORDENADOR DE RH',
            'permissions' => [
                'horas_extras' => ['approve' => '1'],
                'justificativa' => ['approve' => '1'],
                'troca_turno' => ['approve' => '1'],
                'servico_externo' => ['approve' => '1'],
            ],
        ];

        self::assertTrue(canAccessApprovalCenter($rhCoordinator));
        self::assertTrue(canAccessRequestReports($rhCoordinator));
        self::assertTrue(canApproveStep($rhCoordinator, 'pendente_supervisor'));
        self::assertFalse(canApproveStep($rhCoordinator, 'pendente_rh'));
        self::assertTrue(canApproveStepForDepartment($rhCoordinator, 'pendente_supervisor', 10, [10]));
        self::assertTrue(canApproveRequestStep(
            $rhCoordinator,
            'pendente_supervisor',
            'troca_turno',
            10,
            ['supervisor'],
            [10]
        ));
        self::assertFalse(canApproveRequestStep(
            ['nivel' => 6, 'cargo' => 'COORDENADOR DE RH', 'permissions' => $rhCoordinator['permissions']],
            'pendente_supervisor',
            'troca_turno',
            10,
            ['supervisor'],
            [10]
        ));
        self::assertSame(
            '0',
            defaultRhModulePermissionsForUser(4, 'RH', 'COORDENADOR DE RH')['troca_turno']['approve']
        );
    }

    public function testHumanResourcesProfileCannotApproveSupervisorStage(): void
    {
        $rhUser = [
            'nivel' => 6,
            'permissions' => ['horas_extras' => ['approve' => '1']],
        ];

        self::assertFalse(canApproveStep($rhUser, 'pendente_supervisor'));
        self::assertFalse(canApproveRequestStep(
            $rhUser,
            'pendente_supervisor',
            'horas_extras',
            10,
            ['supervisor'],
            [10]
        ));
    }

    public function testSupervisorGetsApprovalCenterAndAreaScopedReportsByDefault(): void
    {
        self::assertTrue(canAccessApprovalCenter(['nivel' => 4]));
        self::assertTrue(canAccessRequestReports(['nivel' => 4]));
        self::assertFalse(canAccessRequestReports(['nivel' => 4, 'cargo' => 'LIDER DE EXPEDICAO']));
        self::assertFalse(canAccessRequestReports(['nivel' => 4, 'permissions' => ['relatorios' => ['access' => '0']]]));
        self::assertSame(
            ['access' => '1', 'create' => '1', 'approve' => '1', 'cancel' => '1'],
            defaultRhModulePermissionsForLevel(4)['horas_extras']
        );
        self::assertTrue(canAccessApprovalCenter(['nivel' => 4, 'cargo' => 'SUPERVISOR']));
        self::assertFalse(canAccessApprovalCenter(['nivel' => 4, 'cargo' => 'LIDER DE EXPEDICAO']));
    }

    public function testSupervisorScreenAccessCanStillBeGrantedExplicitly(): void
    {
        $user = [
            'nivel' => 4,
            'permissions' => [
                'central' => ['access' => '1'],
                'relatorios' => ['access' => '1'],
            ],
        ];

        self::assertTrue(canAccessApprovalCenter($user));
        self::assertTrue(canAccessRequestReports($user));
    }

    public function testRequestReportScopeIsLimitedByRoleAndConfiguredDepartments(): void
    {
        self::assertSame(
            ['type' => 'departments', 'ids' => [10, 11]],
            requestReportScope(
                ['nivel' => 4],
                7,
                [10, 0, 11, 10]
            )
        );
        self::assertSame(
            ['type' => 'departments', 'ids' => []],
            requestReportScope(['nivel' => 4], 7, [])
        );
        self::assertSame(
            ['type' => 'all'],
            requestReportScope(['nivel' => 6], 7, [])
        );
        self::assertSame(
            ['type' => 'requester', 'user_id' => 7],
            requestReportScope(['nivel' => 2], 7, [10])
        );
        self::assertSame(
            ['type' => 'employee_or_requester', 'user_id' => 7],
            requestReportScope(['nivel' => 2, 'cargo' => 'OPERADOR DE PRODUCAO'], 7, [10])
        );
        self::assertSame(
            ['type' => 'requester', 'user_id' => 7],
            requestReportScope(['nivel' => 7], 7, [])
        );
        self::assertSame(
            ['type' => 'administrative'],
            requestAreaDataScope(['nivel' => 7], 7, [])
        );
    }

    public function testRequestDataScopeConditionMatchesTheGrantedArea(): void
    {
        self::assertSame(
            'r.departamento_id IN (10,11)',
            requestDataScopeCondition(['type' => 'departments', 'ids' => [10, 0, 11, 10]], 7, 'r')
        );
        self::assertSame(
            '1=0',
            requestDataScopeCondition(['type' => 'departments', 'ids' => []], 7, 'r')
        );
        self::assertSame(
            'COALESCE(r.funcionario_id, r.user_id) = 7',
            requestDataScopeCondition(['type' => 'employee_or_requester'], 7, 'r')
        );
        self::assertSame(
            '(COALESCE(r.lanche, 0) = 1 OR COALESCE(r.taxi, 0) = 1)',
            requestDataScopeCondition(['type' => 'administrative'], 7, 'r', 'horas_extras')
        );
        self::assertSame(
            '1=0',
            requestDataScopeCondition(['type' => 'administrative'], 7, 'r', 'servico_externo')
        );
        self::assertSame(
            '1=0',
            requestDataScopeCondition(['type' => 'administrative'], 7, 'r', 'justificativa')
        );
        self::assertSame(
            'r.user_id = 7',
            requestDataScopeCondition(['type' => 'requester'], 7, 'r')
        );
        self::assertSame(
            '1=1',
            requestDataScopeCondition(['type' => 'all'], 7, 'r')
        );
    }

    public function testRequestSubmittersAndEmployeesCannotApproveTheirOwnRequests(): void
    {
        self::assertTrue(isApprovalSelfRequest(['user_id' => 7, 'funcionario_id' => 12], 7));
        self::assertTrue(isApprovalSelfRequest(['user_id' => 12, 'funcionario_id' => 7], 7));
        self::assertFalse(isApprovalSelfRequest(['user_id' => 12, 'funcionario_id' => 13], 7));
        self::assertTrue(isApprovalSelfRequest(['user_id' => 12], 0));
    }

    public function testHumanResourcesAccessIsGrantedByJobTitleNotDepartment(): void
    {
        $user = ['nivel' => 4, 'cargo' => 'COORDENADOR DE RH'];

        self::assertTrue(approvalRoles($user)['rh']);
        self::assertTrue(canAccessApprovalCenter($user));
        self::assertTrue(canAccessRequestReports($user));
        self::assertFalse(canAccessApprovalCenter([
            'nivel' => 4,
            'cargo' => 'COORDENADOR DE RH',
            'permissions' => ['central' => ['access' => '0']],
        ]));
        self::assertFalse(approvalRoles(['nivel' => 4, 'setor' => 'RH'])['rh']);
    }

    public function testHrInternDoesNotGetHumanResourcesAccessByDefault(): void
    {
        foreach ([2, 6] as $level) {
            $user = ['nivel' => $level, 'cargo' => 'ESTAGIÁRIO(A) DE RH'];

            self::assertFalse(isRequestHrRole($user));
            self::assertFalse(approvalRoles($user)['rh']);
            self::assertFalse(canAccessApprovalCenter($user));
            self::assertFalse(canAccessRequestReports($user));
        }
    }

    public function testMultipleEmployeesAreAllowedForEveryHoursExtraCreator(): void
    {
        self::assertTrue(canAddMultipleRequestEmployees(
            ['nivel' => 2, 'cargo' => 'ANALISTA DE LOGISTICA'],
            'horas_extras',
            true
        ));
        self::assertTrue(canAddMultipleRequestEmployees(
            ['nivel' => 2, 'cargo' => 'ASSISTENTE ADMINISTRATIVO'],
            'horas_extras',
            true
        ));
        self::assertFalse(canAddMultipleRequestEmployees(
            ['nivel' => 2, 'cargo' => 'OPERADOR LOGISTICO'],
            'horas_extras',
            false
        ));
    }

    public function testOnlyLeadersAndSystemAdministratorsCanUseMultipleEmployeesInOtherRequestTypes(): void
    {
        $employee = ['nivel' => 2, 'cargo' => 'ANALISTA DE LOGISTICA'];
        $leader = ['nivel' => 3, 'cargo' => 'LIDER DE EXPEDICAO'];

        foreach (['justificativa', 'troca_turno', 'servico_externo'] as $requestType) {
            self::assertFalse(canAddMultipleRequestEmployees($employee, $requestType, true));
            self::assertTrue(canAddMultipleRequestEmployees($leader, $requestType, true));
            self::assertTrue(canAddMultipleRequestEmployees(['nivel' => 5], $requestType, true));
            self::assertFalse(canAddMultipleRequestEmployees($leader, $requestType, false));
        }
    }

    public function testRequestEmployeeSelectionIsRestrictedToTheAllowedDepartment(): void
    {
        self::assertTrue(canSelectRequestEmployeeDepartment(26, 26));
        self::assertFalse(canSelectRequestEmployeeDepartment(20, 26));
        self::assertFalse(canSelectRequestEmployeeDepartment(0, 0));
        self::assertTrue(canSelectRequestEmployeeDepartment(20, 26, true));
    }

    public function testLogisticsLeadersAreScopedToReceivingOrExpedition(): void
    {
        $receivingLeader = ['cargo' => 'LIDER DE RECEBIMENTO', 'departamento_nome' => 'Logística'];
        $expeditionLeader = ['cargo' => 'LIDER DE EXPEDICAO', 'departamento_nome' => 'Logistica'];
        $receivingEmployee = ['cargo' => 'OPERADOR LOGISTICO RECEBIMENTO'];
        $expeditionEmployee = ['cargo' => 'OPERADOR LOGISTICO EXPEDICAO'];
        $genericLogisticsEmployee = ['cargo' => 'ASSISTENTE DE LOGISTICA'];

        self::assertTrue(isRequestLogisticsLeader($receivingLeader));
        self::assertTrue(isRequestLogisticsLeader($expeditionLeader));
        self::assertTrue(isRequestLogisticsLeader([
            'cargo' => 'LIDER DE LOGISTICA',
            'departamento_nome' => 'Recebimento',
        ]));
        self::assertTrue(isRequestLogisticsLeader([
            'cargo' => 'LIDER DE LOGISTICA',
            'departamento_nome' => 'Expedição',
        ]));
        self::assertFalse(isRequestLogisticsLeader(['cargo' => 'LIDER DE PRODUCAO', 'departamento_nome' => 'Logistica']));
        self::assertSame('recebimento', requestEmployeeLogisticsArea($receivingEmployee));
        self::assertSame('expedicao', requestEmployeeLogisticsArea($expeditionEmployee));
        self::assertSame('recebimento', requestEmployeeLogisticsArea(['setor' => 'PRODUCAO - CONTROLE - R']));
        self::assertSame('expedicao', requestEmployeeLogisticsArea(['setor' => 'PRODUCAO - CONTROLE - L']));
        self::assertSame('recebimento', requestEmployeeLogisticsArea(['setor' => 'Complementar | Recebimento']));
        self::assertSame('recebimento', requestEmployeeLogisticsArea(['setor' => 'Recebimento']));
        self::assertSame(
            'expedicao',
            requestEmployeeLogisticsArea(['setor' => hex2bin('457870656469c3a7c3a36f')])
        );
        self::assertNull(requestEmployeeLogisticsArea([
            'cargo' => 'OPERADOR DE RECEBIMENTO',
            'setor' => hex2bin('457870656469c3a7c3a36f'),
        ]));
        self::assertSame(
            'expedicao',
            requestEmployeeLogisticsArea(['departamento_nome' => hex2bin('457870656469c3a7c3a36f')])
        );
        self::assertNull(requestEmployeeLogisticsArea($genericLogisticsEmployee));
        self::assertTrue(canSelectRequestEmployeeLogisticsArea($receivingEmployee, 'recebimento', true));
        self::assertFalse(canSelectRequestEmployeeLogisticsArea($expeditionEmployee, 'recebimento', true));
        self::assertFalse(canSelectRequestEmployeeLogisticsArea($genericLogisticsEmployee, 'recebimento', true));
        self::assertFalse(canSelectRequestEmployeeLogisticsArea($receivingEmployee, null, true));
        self::assertTrue(canSelectRequestEmployeeLogisticsArea($genericLogisticsEmployee, null, false));
    }

    public function testRhAndAdministrativeScreenAccessDoesNotGrantApprovalActions(): void
    {
        foreach ([6 => 'rh', 7 => 'administrativo'] as $level => $stage) {
            $user = ['nivel' => $level];

            self::assertTrue(canAccessApprovalCenter($user));
            self::assertTrue(canAccessRequestReports($user));
            self::assertFalse(
                canViewApprovalRequestStep($user, $stage === 'rh' ? 'pendente_rh' : 'pendente_administrativo', 0, [$stage], [])
            );
            self::assertFalse(canApproveStep($user, $stage === 'rh' ? 'pendente_rh' : 'pendente_administrativo'));
            self::assertFalse(canApproveRequestStep(
                $user,
                $stage === 'rh' ? 'pendente_rh' : 'pendente_administrativo',
                'horas_extras',
                0,
                [$stage],
                []
            ));
        }
    }

    public function testDepartmentsDoNotGrantApprovalOrReportAccess(): void
    {
        $user = ['nivel' => 2, 'departamento_codigo' => 'ADM', 'departamento_nome' => 'Administrativo'];

        self::assertFalse(canAccessApprovalCenter($user));
        self::assertFalse(canAccessRequestReports($user));
    }

    public function testModuleAccessCanBeOverriddenPerUser(): void
    {
        self::assertTrue(userHasModuleAccess(['nivel' => 4], 'relatorios', true));
        self::assertFalse(userHasModuleAccess(['permissions' => ['relatorios' => ['access' => '0']]], 'relatorios', true));
        self::assertTrue(userHasModuleAccess(['permissions' => ['relatorios' => ['access' => '1']]], 'relatorios', false));
        self::assertFalse(userHasModuleAccess(['nivel' => 4], 'relatorios', false));
        self::assertFalse(userHasModuleAccess(['permissions' => ['consultar' => ['access' => '0']]], 'consultar', true));
        self::assertFalse(canAccessApprovalCenter(['nivel' => 4, 'permissions' => ['central' => ['access' => '0']]]));
        self::assertTrue(canAccessApprovalCenter(['nivel' => 2, 'permissions' => ['central' => ['access' => '1']]]));
    }

    public function testRhModuleDefaultsAreAppliedWhenPermissionsAreMissing(): void
    {
        $permissions = applyDefaultRhModulePermissions([], 1, 'PRODUCAO - MONTAGEM', 'OPERADOR MULTIFUNCIONAL');

        self::assertSame(['access' => '1', 'create' => '0'], $permissions['horas_extras']);
        self::assertSame(['access' => '1', 'create' => '1'], $permissions['justificativa']);
        self::assertSame(['access' => '1', 'create' => '1'], $permissions['troca_turno']);
        self::assertSame(['access' => '1', 'create' => '0'], $permissions['servico_externo']);
    }

    public function testExplicitRhModuleDenialOverridesTheLevelDefault(): void
    {
        $permissions = applyDefaultRhModulePermissions([
            'horas_extras' => ['access' => '0'],
            'justificativa' => ['access' => '1', 'create' => '0'],
        ], 1, 'PRODUCAO - MONTAGEM', 'OPERADOR MULTIFUNCIONAL');

        self::assertSame('0', $permissions['horas_extras']['access']);
        self::assertSame('1', $permissions['justificativa']['access']);
        self::assertSame('0', $permissions['justificativa']['create']);
        self::assertSame('1', $permissions['troca_turno']['access']);
    }

    public function testExplicitModuleDenialOverridesSupervisorLevelDefaults(): void
    {
        $permissions = applyDefaultRhModulePermissions([
            'horas_extras' => ['access' => '0', 'create' => '0'],
        ], 4);

        self::assertSame('0', $permissions['horas_extras']['access']);
        self::assertSame('0', $permissions['horas_extras']['create']);
        self::assertSame('1', $permissions['justificativa']['access']);
    }

    public function testRhModuleDefaultsFollowTheCurrentLevelRules(): void
    {
        self::assertSame(['access' => '1', 'create' => '1'], defaultRhModulePermissionsForLevel(2)['servico_externo']);
        self::assertSame(['access' => '1', 'create' => '1', 'approve' => '1', 'cancel' => '1'], defaultRhModulePermissionsForLevel(5)['horas_extras']);
    }

    public function testProductionOperatorCanSubmitOnlyJustificationAndShiftRequestsByDefault(): void
    {
        $permissions = defaultRhModulePermissionsForUser(1, 'PRODUÇÃO - INJEÇÃO', 'OPERADOR MULTIFUNCIONAL');

        self::assertSame(['access' => '1', 'create' => '0'], $permissions['horas_extras']);
        self::assertSame(['access' => '1', 'create' => '1'], $permissions['justificativa']);
        self::assertSame(['access' => '1', 'create' => '1'], $permissions['troca_turno']);
    }

    public function testProductionLeaderCanCreateByDefault(): void
    {
        $permissions = defaultRhModulePermissionsForUser(1, 'PRODUCAO - MONTAGEM', 'SUB LÍDER DE MONTAGEM');

        self::assertTrue(isRequestLeaderRole(['cargo' => 'SUB LÍDER DE MONTAGEM']));
        self::assertFalse(isRequestOperatorRole(['cargo' => 'OPERADOR LÍDER']));
        self::assertSame(['access' => '1', 'create' => '1'], $permissions['horas_extras']);
    }

    public function testAssistantCanCreateRequestForSelfByDefault(): void
    {
        $permissions = defaultRhModulePermissionsForUser(1, 'LOGISTICA', 'ASSISTENTE DE LOGISTICA');

        self::assertSame(['access' => '1', 'create' => '1'], $permissions['horas_extras']);
        self::assertSame(['access' => '1', 'create' => '1'], $permissions['justificativa']);
        self::assertSame(['access' => '1', 'create' => '1'], $permissions['troca_turno']);
        self::assertSame(['access' => '1', 'create' => '1'], $permissions['servico_externo']);
    }

    public function testSystemAdministratorPrivilegesAreNotReducedByJobTitle(): void
    {
        $permissions = defaultRhModulePermissionsForUser(5, '', 'LÍDER');

        self::assertSame(['access' => '1', 'create' => '1', 'approve' => '1', 'cancel' => '1'], $permissions['horas_extras']);
    }

    public function testNonProductionEmployeeCanCreateByDefault(): void
    {
        $permissions = defaultRhModulePermissionsForUser(1, 'ADMINISTRACAO - COMPRAS', 'ANALISTA DE COMPRAS');

        self::assertSame(['access' => '1', 'create' => '1'], $permissions['horas_extras']);
    }

    public function testProductionDepartmentNameAlsoRestrictsNonLeaders(): void
    {
        $permissions = defaultRhModulePermissionsForUser(1, 'MONTAGEM', 'OPERADOR MULTIFUNCIONAL', 'Montagem');

        self::assertSame(['access' => '1', 'create' => '0'], $permissions['horas_extras']);
    }

    public function testUserAdministrationAccessCanBeGrantedOrRevoked(): void
    {
        self::assertFalse(canAccessUserAdministration(['nivel' => 5]));
        self::assertFalse(canAccessUserAdministration(['nivel' => 5, 'permissions' => ['admin_users' => ['access' => '0']]]));
        self::assertTrue(canAccessUserAdministration(['nivel' => 2, 'permissions' => ['admin_users' => ['access' => '1']]]));
        self::assertFalse(canAccessUserAdministration(['nivel' => 2]));
    }

    public function testOrdinaryItUserCannotAccessApprovalSteps(): void
    {
        $user = ['nivel' => 3, 'departamento_codigo' => 'TI', 'departamento_nome' => 'Tecnologia da Informação', 'setor' => 'TI'];

        self::assertFalse(canApproveStep($user, 'pendente_supervisor'));
        self::assertFalse(canApproveStep($user, 'pendente_rh'));
        self::assertFalse(canApproveStep($user, 'pendente_administrativo'));
        self::assertSame([], pendingApprovalStatusesForUser($user));
    }

    public function testSupervisorMayApproveSupervisorStepOnly(): void
    {
        $user = ['nivel' => 4, 'permissions' => ['horas_extras' => ['approve' => '1']]];
        $unprivilegedSupervisor = ['nivel' => 4];

        self::assertTrue(canApproveStep($user, 'pendente_supervisor'));
        self::assertFalse(canApproveStep($user, 'pendente_rh'));
        self::assertFalse(canApproveStep($user, 'pendente_admin'));
        self::assertTrue(canApproveStepForDepartment($user, 'pendente_supervisor', 3, [3]));
        self::assertFalse(canApproveStepForDepartment($user, 'pendente_supervisor', 17, [3]));
        self::assertFalse(canApproveStepForDepartment($unprivilegedSupervisor, 'pendente_supervisor', 3, [3]));
    }

    public function testApprovalRequiresExplicitStageAndModulePermission(): void
    {
        $user = [
            'nivel' => 4,
            'permissions' => ['horas_extras' => ['approve' => '1']],
        ];

        self::assertFalse(canApproveRequestStep($user, 'pendente_rh', 'horas_extras', 17, ['rh'], []));
        self::assertFalse(canApproveRequestStep($user, 'pendente_rh', 'troca_turno', 17, ['rh'], []));
        self::assertFalse(canApproveRequestStep($user, 'pendente_rh', 'horas_extras', 17, ['supervisor'], []));
        self::assertTrue(canApproveRequestStep($user, 'pendente_supervisor', 'horas_extras', 17, ['supervisor'], [17]));
        self::assertFalse(canApproveRequestStep(
            ['nivel' => 4, 'permissions' => ['horas_extras' => ['approve' => '0']]],
            'pendente_supervisor',
            'horas_extras',
            17,
            ['supervisor'],
            [17]
        ));
    }

    public function testSupervisorCanApproveOnlyAssignedDepartmentsAndEnabledModules(): void
    {
        $supervisor = [
            'id' => 14,
            'ativo' => 1,
            'nivel' => 4,
            'permissions' => [
                'horas_extras' => ['access' => '1', 'approve' => '1'],
                'troca_turno' => ['access' => '1', 'approve' => '1'],
                'servico_externo' => ['access' => '1', 'approve' => '0'],
            ],
        ];

        self::assertTrue(canApproveRequestStep($supervisor, 'pendente_supervisor', 'horas_extras', 17, ['supervisor'], [17, 22]));
        self::assertTrue(canApproveRequestStep($supervisor, 'pendente_supervisor', 'troca_turno', 22, ['supervisor'], [17, 22]));
        self::assertFalse(canApproveRequestStep($supervisor, 'pendente_supervisor', 'horas_extras', 23, ['supervisor'], [17, 22]));
        self::assertFalse(canApproveRequestStep($supervisor, 'pendente_supervisor', 'servico_externo', 17, ['supervisor'], [17, 22]));
        self::assertFalse(canApproveRequestStep($supervisor, 'pendente_supervisor', 'horas_extras', 17, [], [17, 22]));
    }

    public function testApprovalReadsCurrentPersistedValuesAndBlocksInactiveUsers(): void
    {
        $supervisor = [
            'id' => 14,
            'ativo' => 1,
            'nivel' => 4,
            'permissions' => ['horas_extras' => ['access' => '1', 'approve' => '0']],
        ];

        self::assertFalse(canApproveRequestStep($supervisor, 'pendente_supervisor', 'horas_extras', 17, ['supervisor'], [17]));

        $supervisor['permissions']['horas_extras']['approve'] = '1';
        self::assertTrue(canApproveRequestStep($supervisor, 'pendente_supervisor', 'horas_extras', 17, ['supervisor'], [17]));

        $supervisor['ativo'] = 0;
        self::assertFalse(canApproveRequestStep($supervisor, 'pendente_supervisor', 'horas_extras', 17, ['supervisor'], [17]));
        self::assertSame(
            'user_inactive',
            evaluateApprovalRequestStep($supervisor, 'pendente_supervisor', 'horas_extras', 17, ['supervisor'], [17])['reason']
        );
    }

    public function testApprovalRequiresTheMatchingProfileAndStage(): void
    {
        $supervisor = [
            'ativo' => 1,
            'nivel' => 2,
            'permissions' => ['horas_extras' => ['approve' => '1']],
        ];
        $administrative = [
            'ativo' => 1,
            'nivel' => 7,
            'permissions' => ['horas_extras' => ['approve' => '1']],
        ];

        self::assertFalse(canApproveRequestStep($supervisor, 'pendente_supervisor', 'horas_extras', 17, ['supervisor'], [17]));
        self::assertFalse(canApproveRequestStep($supervisor, 'pendente_administrativo', 'horas_extras', 0, ['administrativo'], []));
        self::assertTrue(canApproveRequestStep($administrative, 'pendente_administrativo', 'horas_extras', 0, ['administrativo'], []));
    }

    public function testEitherConfiguredSupervisorCanApproveTheSameRequest(): void
    {
        $firstSupervisor = [
            'nivel' => 4,
            'permissions' => ['horas_extras' => ['approve' => '1']],
        ];
        $secondSupervisor = [
            'nivel' => 4,
            'permissions' => ['horas_extras' => ['approve' => '1']],
        ];

        self::assertTrue(canApproveRequestStep($firstSupervisor, 'pendente_supervisor', 'horas_extras', 17, ['supervisor'], [17]));
        self::assertTrue(canApproveRequestStep($secondSupervisor, 'pendente_supervisor', 'horas_extras', 17, ['supervisor'], [17]));
    }

    public function testApprovalStageAccessIsIndependentFromUserLevel(): void
    {
        $user = ['nivel' => 2];

        self::assertFalse(canAccessApprovalStage($user, 'pendente_rh', ['rh']));
        self::assertFalse(canAccessApprovalStage($user, 'pendente_rh', ['supervisor']));
        self::assertSame([], pendingApprovalStatusesForStages(['rh']));
    }

    public function testLevelFourFinancialSupervisorIsNotMisclassifiedAsAdministrative(): void
    {
        $user = [
            'nivel' => 4,
            'departamento_codigo' => 'DIR',
            'departamento_nome' => 'Diretoria',
            'setor' => 'ADMINISTRACAO - CONTABIL FINANCEIRO',
            'permissions' => ['horas_extras' => ['approve' => '1']],
        ];

        self::assertTrue(approvalRoles($user)['supervisor']);
        self::assertFalse(approvalRoles($user)['administrativo']);
        self::assertTrue(canApproveStep($user, 'pendente_supervisor'));
    }

    public function testRhCannotApproveOrSeeRequestsInTheApprovalQueue(): void
    {
        $user = ['nivel' => 6, 'permissions' => ['horas_extras' => ['approve' => '1']]];

        self::assertFalse(canApproveStep($user, 'pendente_rh'));
        self::assertFalse(canAccessApprovalStage($user, 'pendente_rh', ['rh']));
        self::assertFalse(canViewApprovalRequestStep($user, 'pendente_rh', 0, ['rh'], []));
        self::assertFalse(canApproveStep($user, 'pendente_admin'));
        self::assertFalse(canApproveStep($user, 'pendente_supervisor'));
        self::assertSame([], pendingApprovalStatusesForUser($user));
    }

    public function testRhDepartmentDoesNotGrantRhApprovalRoleToLevelFourUser(): void
    {
        $user = ['nivel' => 4, 'setor' => 'RH', 'permissions' => ['horas_extras' => ['approve' => '1']]];

        self::assertFalse(approvalRoles($user)['rh']);
        self::assertTrue(approvalRoles($user)['supervisor']);
        self::assertFalse(canApproveStep($user, 'pendente_rh'));
        self::assertTrue(canApproveStep($user, 'pendente_supervisor'));
        self::assertTrue(canApproveStepForDepartment($user, 'pendente_supervisor', 1, [1]));
        self::assertFalse(canApproveStepForDepartment($user, 'pendente_supervisor', 8, [1]));
        self::assertSame(['pendente_supervisor'], pendingApprovalStatusesForUser($user));
    }

    public function testSystemAdministratorRemainsPrivilegedSeparately(): void
    {
        $user = ['nivel' => 5];

        self::assertTrue(canApproveStep($user, 'pendente_supervisor'));
        self::assertFalse(canApproveStep($user, 'pendente_rh'));
        self::assertTrue(canApproveStep($user, 'pendente_admin'));
        self::assertTrue(canApproveStepForDepartment($user, 'pendente_supervisor', 999, []));
    }

    public function testRhUserHasNoApprovalQueueItems(): void
    {
        $user = ['nivel' => 6];

        self::assertSame([], pendingApprovalStatusesForUser($user));
        self::assertFalse(in_array('pendente_admin', pendingApprovalStatusesForUser($user), true));
    }

    public function testAdministrativeDefaultDoesNotRewritePermissionsOnPageLoad(): void
    {
        $adminUsers = file_get_contents(__DIR__ . '/../../app/Http/Intranet/admin_users.php');

        self::assertIsString($adminUsers);
        self::assertStringNotContainsString('$normalizeExistingUsers = true', $adminUsers);
        self::assertStringNotContainsString("normalize_levels", $adminUsers);
    }

    public function testApprovalStatusNormalizationKeepsWorkflowValuesConsistent(): void
    {
        self::assertSame('pendente_supervisor', normalizeApprovalStatusValue('Pendente'));
        self::assertSame('pendente_supervisor', normalizeApprovalStatusValue('pende'));
        self::assertSame('pendente_rh', normalizeApprovalStatusValue('Pendente RH'));
        self::assertSame('pendente_rh', normalizeApprovalStatusValue('aprovado_supervisor'));
        self::assertSame('aprovado_rh', normalizeApprovalStatusValue('Aprovado RH'));
        self::assertSame('rejeitado', normalizeApprovalStatusValue('Rejeitado'));
    }
}
