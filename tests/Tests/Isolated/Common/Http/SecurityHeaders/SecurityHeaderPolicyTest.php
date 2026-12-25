<?php

/**
 * Tests for SecurityHeaderPolicy
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Http\SecurityHeaders;

use OpenEMR\Common\Http\SecurityHeaders\SecurityHeaderPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\ParameterBag;

final class SecurityHeaderPolicyTest extends TestCase
{
    public function testDefaults(): void
    {
        $policy = SecurityHeaderPolicy::fromEnvironment(new ParameterBag());

        self::assertSame([
            'Content-Security-Policy' => "frame-ancestors 'self'",
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Permissions-Policy' => 'accelerometer=(), geolocation=(self), gyroscope=(), magnetometer=(), midi=()',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
        ], $policy->missingFrom(new HeaderBag()));
    }

    #[DataProvider('overrideProvider')]
    public function testEnvironmentOverride(string $variable, string $configured, string $header, ?string $expected): void
    {
        $policy = SecurityHeaderPolicy::fromEnvironment(new ParameterBag([$variable => $configured]));

        self::assertSame($expected, $policy->missingFrom(new HeaderBag())[$header] ?? null);
    }

    /**
     * @return array<string, array{string, string, string, ?string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function overrideProvider(): array
    {
        $frame = 'OPENEMR__HEADER_X_FRAME_OPTIONS';
        $hsts = 'OPENEMR__HEADER_STRICT_TRANSPORT_SECURITY';

        return [
            'replaced' => [$frame, 'DENY', 'X-Frame-Options', 'DENY'],
            'turned off' => [$frame, 'off', 'X-Frame-Options', null],
            'turned off in capitals' => [$frame, 'OFF', 'X-Frame-Options', null],
            'blank keeps the default' => [$frame, ' ', 'X-Frame-Options', 'SAMEORIGIN'],
            'HSTS is opt-in' => [$hsts, 'max-age=300', 'Strict-Transport-Security', 'max-age=300'],
        ];
    }

    /**
     * @param array<string, string> $environment
     * @param array<string, string> $pageHeaders
     */
    #[DataProvider('frameAncestorsProvider')]
    public function testContentSecurityPolicyKeepsDenyInForce(array $environment, array $pageHeaders, ?string $expected): void
    {
        $missing = SecurityHeaderPolicy::fromEnvironment(new ParameterBag($environment))
            ->missingFrom(new HeaderBag($pageHeaders));

        self::assertSame($expected, $missing['Content-Security-Policy'] ?? null);
    }

    /**
     * @return array<string, array{array<string, string>, array<string, string>, ?string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function frameAncestorsProvider(): array
    {
        $deny = ['OPENEMR__HEADER_X_FRAME_OPTIONS' => 'deny'];
        $policy = ['OPENEMR__HEADER_CONTENT_SECURITY_POLICY' => "frame-ancestors 'self' https://example.org"];

        return [
            'site denies framing' => [$deny, [], "frame-ancestors 'none'"],
            'page denies framing' => [[], ['X-Frame-Options' => 'DENY'], "frame-ancestors 'none'"],
            'page is looser than the site' => [$deny, ['X-Frame-Options' => 'SAMEORIGIN'], "frame-ancestors 'self'"],
            'site chose its own policy' => [$deny + $policy, [], "frame-ancestors 'self' https://example.org"],
            'site chose a policy that matches the default' => [
                $deny + ['OPENEMR__HEADER_CONTENT_SECURITY_POLICY' => "frame-ancestors 'self'"],
                [],
                "frame-ancestors 'self'",
            ],
            'site turned the policy off' => [$deny + ['OPENEMR__HEADER_CONTENT_SECURITY_POLICY' => 'off'], [], null],
            'page sent its own policy' => [$deny, ['Content-Security-Policy' => "default-src 'self'"], null],
        ];
    }

    public function testHeaderThePageSetIsNotMissing(): void
    {
        $missing = SecurityHeaderPolicy::fromEnvironment(new ParameterBag())
            ->missingFrom(new HeaderBag(['x-frame-options' => 'DENY']));

        self::assertArrayNotHasKey('X-Frame-Options', $missing);
        self::assertArrayHasKey('X-Content-Type-Options', $missing);
    }
}
