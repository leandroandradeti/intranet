<?php

declare(strict_types=1);

require_once __DIR__ . '/../../app/Http/Shared/safety_indicator_auth.php';

use PHPUnit\Framework\TestCase;

final class SafetyIndicatorAuthTest extends TestCase
{
    public function testForwardsOnlyAValidSafetySessionCookie(): void
    {
        self::assertSame(
            "Cookie: safety_sid=abcdefghijklmnopqrstuvwxyz\r\n",
            buildSafetyIndicatorCookieHeader([
                'safety_sid' => 'abcdefghijklmnopqrstuvwxyz',
                'PHPSESSID' => 'intranet-session-must-not-be-forwarded',
            ])
        );
    }

    public function testDoesNotForwardMissingOrMalformedSafetySessionCookies(): void
    {
        self::assertNull(buildSafetyIndicatorCookieHeader([]));
        self::assertNull(buildSafetyIndicatorCookieHeader(['safety_sid' => "valid-session\r\nX-Injected: yes"]));
        self::assertNull(buildSafetyIndicatorCookieHeader(['safety_sid' => str_repeat('a', 257)]));
    }
}
