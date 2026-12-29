<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/Dashboard.php';

final class DashboardTest extends TestCase
{
    public function testSystemStatusIsVisibleOnlyToAdministratorsAndItUsers(): void
    {
        self::assertTrue(canViewDashboardSystemStatus(['nivel' => 5]));
        self::assertTrue(canViewDashboardSystemStatus(['nivel' => 2, 'departamento_codigo' => 'TI']));
        self::assertTrue(canViewDashboardSystemStatus(['nivel' => 2, 'departamento_nome' => 'Tecnologia da Informação']));
        self::assertFalse(canViewDashboardSystemStatus(['nivel' => 2, 'setor' => 'Suporte TI']));
        self::assertFalse(canViewDashboardSystemStatus(['nivel' => 2, 'departamento_nome' => 'Produção']));
    }

    public function testItDepartmentIsRecognizedFromDepartmentOrSector(): void
    {
        self::assertTrue(isDashboardItUser(['departamento_nome' => 'Tecnologia da Informacao']));
        self::assertTrue(isDashboardItUser(['setor' => 'Suporte TI']));
        self::assertFalse(isDashboardItUser(['departamento_nome' => 'Recursos Humanos']));
    }

    public function testOnlyKnownIntranetHealthTargetsAreChecked(): void
    {
        self::assertTrue(isDashboardHealthUrlSupported('http://127.0.0.1/chamados/login.php'));
        self::assertTrue(isDashboardHealthUrlSupported('http://127.0.0.1:3060/'));
        self::assertTrue(isDashboardHealthUrlSupported('http://127.0.0.1:3003/'));
        self::assertFalse(isDashboardHealthUrlSupported('https://127.0.0.1:3060/'));
        self::assertFalse(isDashboardHealthUrlSupported('http://127.0.0.1:3306/'));
        self::assertFalse(isDashboardHealthUrlSupported('http://127.0.0.1:3306/'));
    }

    public function testClassifiesHttpResponsesAndSlowServices(): void
    {
        self::assertSame('operacional', classifyDashboardServiceStatus(200, 500));
        self::assertSame('operacional', classifyDashboardServiceStatus(302, 150));
        self::assertSame('instavel', classifyDashboardServiceStatus(403, 100));
        self::assertSame('instavel', classifyDashboardServiceStatus(200, 501));
        self::assertSame('indisponivel', classifyDashboardServiceStatus(503, 100));
        self::assertSame('indisponivel', classifyDashboardServiceStatus(null, 700));
    }

    public function testManualStatusOverridesAutomaticStatusButKeepsHttpResult(): void
    {
        $automatic = [
            'status' => 'operacional',
            'http_status' => 200,
            'latency_ms' => 80,
        ];

        $manual = applyDashboardManualStatus($automatic, 'indisponivel');
        self::assertSame('indisponivel', $manual['status']);
        self::assertSame('operacional', $manual['automatic_status']);
        self::assertTrue($manual['is_manual']);

        $invalid = applyDashboardManualStatus($automatic, 'custom');
        self::assertSame('operacional', $invalid['status']);
        self::assertFalse($invalid['is_manual']);
    }

    public function testAnnouncementAttachmentMetadataIsDecodedAndValidated(): void
    {
        $validAttachment = [
            'name' => 'manual.pdf',
            'stored_name' => str_repeat('a', 32) . '.pdf',
            'mime' => 'application/pdf',
            'size' => 1024,
        ];
        $invalidAttachment = array_merge($validAttachment, ['stored_name' => '../manual.pdf']);

        self::assertSame(
            [$validAttachment],
            decodeDashboardAnnouncementAttachments(json_encode([$validAttachment, $invalidAttachment]))
        );
        self::assertSame([], decodeDashboardAnnouncementAttachments('invalid json'));
        self::assertSame([], decodeDashboardAnnouncementAttachments(null));
    }

    public function testAnnouncementAttachmentTypesAreLimitedToExpectedMimeTypes(): void
    {
        $allowed = dashboardAnnouncementAllowedMimeTypes();
        $limits = dashboardAnnouncementUploadLimits();

        self::assertContains('application/pdf', $allowed['pdf']);
        self::assertContains('image/png', $allowed['png']);
        self::assertContains('application/zip', $allowed['docx']);
        self::assertArrayNotHasKey('php', $allowed);
        self::assertArrayNotHasKey('html', $allowed);
        self::assertSame(5, $limits['max_files']);
        self::assertLessThanOrEqual(10 * 1024 * 1024, $limits['max_file_size']);
        self::assertLessThanOrEqual(5 * $limits['max_file_size'], $limits['max_total_size']);
    }

    public function testOnlyImagesAndPdfAttachmentsCanBePreviewedInline(): void
    {
        self::assertTrue(isDashboardAnnouncementPreviewable(['mime' => 'image/png']));
        self::assertTrue(isDashboardAnnouncementPreviewable(['mime' => 'image/jpeg']));
        self::assertTrue(isDashboardAnnouncementPreviewable(['mime' => 'image/webp']));
        self::assertTrue(isDashboardAnnouncementPreviewable(['mime' => 'application/pdf']));
        self::assertFalse(isDashboardAnnouncementPreviewable(['mime' => 'application/zip']));
        self::assertFalse(isDashboardAnnouncementPreviewable(['mime' => 'text/html']));
        self::assertFalse(isDashboardAnnouncementPreviewable([]));
    }

    public function testAnnouncementAttachmentSignaturesMatchTheirExtensions(): void
    {
        $temporaryFile = tempnam(sys_get_temp_dir(), 'dashboard-attachment-test-');
        self::assertNotFalse($temporaryFile);

        try {
            file_put_contents($temporaryFile, "%PDF-1.7\n");
            self::assertTrue(dashboardAnnouncementFileSignatureMatches($temporaryFile, 'pdf'));
            self::assertFalse(dashboardAnnouncementFileSignatureMatches($temporaryFile, 'png'));

            file_put_contents($temporaryFile, "\x89PNG\r\n\x1A\n");
            self::assertTrue(dashboardAnnouncementFileSignatureMatches($temporaryFile, 'png'));
        } finally {
            unlink($temporaryFile);
        }
    }
}
