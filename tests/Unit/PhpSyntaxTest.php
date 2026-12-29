<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class PhpSyntaxTest extends TestCase
{
    public function testCorePhpFilesHaveValidSyntax(): void
    {
        $projectRoot = dirname(__DIR__, 2);
        $files = array_merge(
            glob($projectRoot . '/public/*.php') ?: [],
            glob($projectRoot . '/app/Http/*/*.php') ?: [],
            glob($projectRoot . '/includes/*.php') ?: [],
            [$projectRoot . '/app/bootstrap.php']
        );

        foreach ($files as $file) {
            $output = [];
            $exitCode = 0;
            exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file), $output, $exitCode);
            self::assertSame(0, $exitCode, implode(PHP_EOL, $output));
        }
    }

    public function testPublicEntryPointsUseLocalBootstrapAndImplementation(): void
    {
        $projectRoot = dirname(__DIR__, 2);
        $entryPoints = glob($projectRoot . '/public/*.php') ?: [];
        self::assertNotEmpty($entryPoints);

        foreach ($entryPoints as $entryPoint) {
            $contents = file_get_contents($entryPoint);
            self::assertNotFalse($contents);
            self::assertStringContainsString(
                "require_once dirname(__DIR__) . '/app/bootstrap.php';",
                $contents
            );
        }
    }

    public function testNoExternalRhApplicationDependencyRemainsInPublicAdapters(): void
    {
        $projectRoot = dirname(__DIR__, 2);
        $entryPoints = glob($projectRoot . '/public/*.php') ?: [];

        foreach ($entryPoints as $entryPoint) {
            $contents = file_get_contents($entryPoint);
            self::assertNotFalse($contents);
            self::assertStringNotContainsString('/' . 'rh' . '/app/', $contents);
        }
    }

    public function testDashboardExplainsUnconfiguredModuleAccess(): void
    {
        $projectRoot = dirname(__DIR__, 2);
        $dashboard = file_get_contents($projectRoot . '/app/Http/Intranet/index.php');

        self::assertNotFalse($dashboard);
        self::assertStringContainsString('data-module-integration="true"', $dashboard);
        self::assertStringContainsString('id="integrationModuleDialog"', $dashboard);
        self::assertStringContainsString('Integração não configurada', $dashboard);
    }

    public function testSensitiveArtifactDirectoriesAreNotTracked(): void
    {
        $projectRoot = dirname(__DIR__, 2);
        self::assertDirectoryDoesNotExist($projectRoot . '/UserEventView');
        self::assertDirectoryDoesNotExist($projectRoot . '/backups');
        self::assertDirectoryDoesNotExist($projectRoot . '/docs/screenshots');
    }
}
