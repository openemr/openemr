<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Sherwin Gaddis <sherwingaddis@gmail.com>
 * @copyright Copyright (c) 2026 Sherwin Gaddis
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Http;

use GuzzleHttp\Psr7\ServerRequest;
use OpenEMR\Http\Controller\CoreHealthController;
use OpenEMR\Http\Middleware\PluginAuthMiddleware;
use OpenEMR\Http\PrimaryRouter;
use OpenEMR\Plugin\EnabledPluginsFile;
use OpenEMR\Plugin\PluginAuth;
use OpenEMR\Plugin\PluginRegistry;
use OpenEMR\Plugin\RouteDefinition;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class PrimaryRouterTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/oe-primary-router-' . bin2hex(random_bytes(4));
        mkdir($this->tempDir, 0700, true);
    }

    protected function tearDown(): void
    {
        $file = $this->tempDir . '/' . EnabledPluginsFile::FILENAME;
        if (is_file($file)) {
            unlink($file);
        }
        if (is_dir($this->tempDir)) {
            rmdir($this->tempDir);
        }
    }

    public function testMatchReturnsHealthResponse(): void
    {
        $router = $this->makeRouter();
        $request = new ServerRequest('GET', 'http://localhost/_oe/_core/health');
        $response = $router->match($request);

        $this->assertNotNull($response);
        $this->assertSame(200, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        $this->assertIsArray($body);
        $this->assertTrue($body['ok']);
        $this->assertSame('openemr-primary-router', $body['service']);
    }

    public function testUnmatchedPathReturnsNull(): void
    {
        $router = $this->makeRouter();
        $request = new ServerRequest('GET', 'http://localhost/interface/main/main_screen.php');
        $this->assertNull($router->match($request));
    }

    public function testSessionAuthRouteIsDeniedUntilMiddlewareComplete(): void
    {
        $router = $this->makeRouter([
            new RouteDefinition(
                name: 'protected',
                path: '/_oe/_core/protected',
                methods: ['GET'],
                controller: CoreHealthController::class,
                auth: PluginAuth::Session,
            ),
        ]);
        $request = new ServerRequest('GET', 'http://localhost/_oe/_core/protected');
        $response = $router->match($request);
        $this->assertNotNull($response);
        $this->assertSame(401, $response->getStatusCode());
    }

    /**
     * @param list<RouteDefinition> $extraCore
     */
    private function makeRouter(array $extraCore = []): PrimaryRouter
    {
        $core = array_merge([
            new RouteDefinition(
                name: 'oe_core_health',
                path: '/_oe/_core/health',
                methods: ['GET'],
                controller: CoreHealthController::class,
                auth: PluginAuth::None,
                csrf: false,
            ),
        ], $extraCore);

        $registry = new PluginRegistry(
            new EnabledPluginsFile($this->tempDir),
            new NullLogger(),
            coreRoutes: $core,
        );

        return new PrimaryRouter(
            $registry,
            new PluginAuthMiddleware(new NullLogger()),
            new NullLogger(),
            static fn(string $class): object => new $class(),
        );
    }
}
