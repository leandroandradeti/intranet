<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/SystemAccess.php';

final class SystemAccessTest extends TestCase
{
    public function testKnownDashboardUrlsResolveToStableKeys(): void
    {
        self::assertSame('chamados_ti', inferDashboardSystemKey('/chamados/login.php', 1));
        self::assertSame('conferencia_expedicao', inferDashboardSystemKey('http://127.0.0.1:3060/', 2));
        self::assertSame('inv_programacao', inferDashboardSystemKey('http://127.0.0.1:5000/', 3));
        self::assertSame('ppc_monitor', inferDashboardSystemKey('http://127.0.0.1:8050/', 4));
        self::assertSame('solicitacao_rh', inferDashboardSystemKey('/intranet/modulo_rh.php', 5));
        self::assertSame('welcome_board', inferDashboardSystemKey('http://127.0.0.1:4000/config', 6));
    }

    public function testDefaultAccessAllowsOnlyChamadosAndRh(): void
    {
        self::assertTrue(userCanAccessSystem([], 'chamados_ti'));
        self::assertTrue(userCanAccessSystem([], 'solicitacao_rh'));
        self::assertFalse(userCanAccessSystem([], 'conferencia_expedicao'));
        self::assertFalse(userCanAccessSystem([], 'inv_programacao'));
        self::assertFalse(userCanAccessSystem([], 'ppc_monitor'));
        self::assertFalse(userCanAccessSystem([], 'welcome_board'));
        self::assertFalse(userCanAccessSystem([], 'system_99'));
        self::assertFalse(userCanAccessSystem([], 'lab'));
    }

    public function testExplicitAccessOverridesTheDefault(): void
    {
        self::assertFalse(userCanAccessSystem(['chamados_ti' => false], 'chamados_ti'));
        self::assertTrue(userCanAccessSystem(['chamados_ti' => true], 'chamados_ti'));
        self::assertTrue(userCanAccessSystem(['solicitacao_rh' => true], 'solicitacao_rh'));
        self::assertTrue(userCanAccessSystem(['conferencia_expedicao' => true], 'conferencia_expedicao'));
        self::assertTrue(userCanAccessSystem(['lab' => true], 'lab'));
    }
}