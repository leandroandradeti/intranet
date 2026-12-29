<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/includes/RequestProtocol.php';

final class RequestProtocolTest extends TestCase
{
    public function testLocalRhModuleUsesNoFretadoField(): void
    {
        $projectRoot = dirname(__DIR__, 2);
        $module = file_get_contents($projectRoot . '/app/Http/RecursosHumanos/modulo_rh.php');
        $approval = file_get_contents($projectRoot . '/app/Http/RecursosHumanos/aprovar_solicitacoes_rh.php');

        self::assertNotFalse($module);
        self::assertNotFalse($approval);
        self::assertStringContainsString('name="lanche[]"', $module);
        self::assertStringContainsString('name="taxi[]"', $module);
        self::assertStringNotContainsString('utiliza_fretado', $module);
        self::assertStringNotContainsString('window.prompt(', $approval);
    }

    public function testLocalRhReportUsesInSystemConfirmationControls(): void
    {
        $projectRoot = dirname(__DIR__, 2);
        $report = file_get_contents($projectRoot . '/app/Http/RecursosHumanos/relatorios_historico.php');
        $consultation = file_get_contents($projectRoot . '/app/Http/RecursosHumanos/consultar_solicitacoes_rh.php');

        self::assertNotFalse($report);
        self::assertNotFalse($consultation);
        self::assertStringContainsString('data-writeoff-confirm', $report);
        self::assertStringContainsString('id="writeoffConfirmModal"', $report);
        self::assertStringContainsString('id="deleteConfirmModal"', $consultation);
        self::assertStringNotContainsString('window.confirm(', $consultation);
    }

}
