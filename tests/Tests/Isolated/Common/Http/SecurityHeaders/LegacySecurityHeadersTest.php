<?php

/**
 * Tests for LegacySecurityHeaders, including the headers a real server sends
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Http\SecurityHeaders;

use GuzzleHttp\Client;
use OpenEMR\Common\Http\SecurityHeaders\LegacySecurityHeaders;
use OpenEMR\Common\Http\SecurityHeaders\SecurityHeaderPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\Process\Process;

#[Large]
final class LegacySecurityHeadersTest extends TestCase
{
    private static Process $server;
    private static Client $http;

    public static function setUpBeforeClass(): void
    {
        $address = '127.0.0.1:8766';
        self::$server = new Process(['php', '-S', $address, __DIR__ . '/Fixture/legacy_page.php']);
        self::$server->start();
        self::$server->waitUntil(
            static fn(string $type, string $output): bool => str_contains($output, 'started'),
        );
        self::$http = new Client([
            'base_uri' => "http://$address",
            'http_errors' => false,
            'allow_redirects' => false,
            'timeout' => 10,
        ]);
    }

    public static function tearDownAfterClass(): void
    {
        self::$server->stop();
    }

    #[DataProvider('pageProvider')]
    public function testEachHeaderIsSentOnce(string $page, int $status, string $frameOptions): void
    {
        $response = self::$http->get("/$page");

        self::assertSame($status, $response->getStatusCode());
        self::assertSame([$frameOptions], $response->getHeader('X-Frame-Options'));
        self::assertSame(['nosniff'], $response->getHeader('X-Content-Type-Options'));
    }

    /**
     * @return array<string, array{string, int, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function pageProvider(): array
    {
        return [
            'page that echoes' => ['echo', 200, 'SAMEORIGIN'],
            'page with its own header, like the login pages' => ['own-header', 200, 'DENY'],
            'page that sends a Symfony response' => ['response', 200, 'DENY'],
            'redirect' => ['redirect', 302, 'SAMEORIGIN'],
            'uncaught error' => ['error', 500, 'SAMEORIGIN'],
        ];
    }

    public function testServerSurvivesAPageWithNoBody(): void
    {
        $empty = self::$http->get('/empty');
        self::assertSame(['nosniff'], $empty->getHeader('X-Content-Type-Options'));

        // Reading Cache-Control uses a regular expression. If that ran after
        // the pcre extension shut down, this request crashes the server.
        self::assertSame(200, self::$http->get('/response')->getStatusCode());
    }

    public function testReadsHeaderLinesWithoutRegardToCase(): void
    {
        $missing = (new LegacySecurityHeaders(SecurityHeaderPolicy::fromEnvironment(new ParameterBag())))
            ->missingFrom(["content-security-policy: default-src 'self' https://example.org:8443", 'X-Powered-By: PHP']);

        self::assertArrayNotHasKey('Content-Security-Policy', $missing);
        self::assertArrayHasKey('X-Frame-Options', $missing);
    }
}
