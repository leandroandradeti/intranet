<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/includes/Theme.php';

final class ThemePreferencesTest extends TestCase
{
    public function testOnlyExplicitLightAndDarkChoicesArePersistableThemes(): void
    {
        self::assertSame('claro', rhThemeNormalizePreference('claro'));
        self::assertSame('escuro', rhThemeNormalizePreference('escuro'));
        self::assertSame('colorido', rhThemeNormalizePreference('colorido'));
        self::assertSame('colorido', rhThemeNormalizePreference(null));
        self::assertSame('colorido', rhThemeNormalizePreference('invalid'));
    }

    public function testAuthenticatedHtmlReceivesSharedAssetsAndThemeSelector(): void
    {
        $originalSession = $_SESSION ?? null;
        $_SESSION = [
            'user_id' => 135,
            'ui_theme' => 'escuro',
            'theme_preferences_csrf' => 'csrf-test-token',
        ];

        try {
            $html = rhThemeInjectResponse(
                '<!doctype html><html lang="pt-BR"><head><title>Dashboard</title></head>'
                . '<body><nav class="navbar"><span>Menu</span></nav></body></html>'
            );

            self::assertStringContainsString('data-theme="escuro"', $html);
            self::assertStringContainsString('/shared/theme/theme.css', $html);
            self::assertStringContainsString('data-user-id="135"', $html);
            self::assertStringContainsString('data-csrf="csrf-test-token"', $html);
            self::assertStringContainsString('data-endpoint="/intranet/theme_preferences.php"', $html);
            self::assertSame(1, substr_count($html, 'class="shared-theme-picker"'));
            self::assertLessThan(
                strpos($html, '</nav>'),
                strpos($html, 'class="shared-theme-picker"'),
                'The theme selector should be inserted into the existing navbar.'
            );
        } finally {
            if ($originalSession === null) {
                unset($_SESSION);
            } else {
                $_SESSION = $originalSession;
            }
        }
    }

    public function testUnauthenticatedHtmlKeepsColoridoWithoutDisplayingUserControls(): void
    {
        $originalSession = $_SESSION ?? null;
        unset($_SESSION);

        try {
            $html = rhThemeInjectResponse(
                '<!doctype html><html lang="pt-BR"><head><title>Login</title></head>'
                . '<body><main>Login</main></body></html>'
            );

            self::assertStringContainsString('data-theme="colorido"', $html);
            self::assertStringContainsString('/shared/theme/theme.css', $html);
            self::assertStringNotContainsString('class="shared-theme-picker"', $html);
            self::assertStringNotContainsString('data-user-id=', $html);
        } finally {
            if ($originalSession !== null) {
                $_SESSION = $originalSession;
            }
        }
    }
}
