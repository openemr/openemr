<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Sherwin Gaddis <sherwingaddis@gmail.com>
 * @copyright Copyright (c) 2026 Sherwin Gaddis
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Plugin;

use OpenEMR\Http\Controller\CoreHealthController;
use OpenEMR\Plugin\EnabledPluginsFile;
use OpenEMR\Plugin\PluginAuth;
use OpenEMR\Plugin\PluginRegistry;
use OpenEMR\Plugin\RouteDefinition;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;

final class PluginRegistryTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/oe-plugin-reg-' . bin2hex(random_bytes(4));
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

    public function testCoreRoutesArePresentWithoutPlugins(): void
    {
        $registry = new PluginRegistry(
            new EnabledPluginsFile($this->tempDir),
            new NullLogger(),
            coreRoutes: [
                new RouteDefinition(
                    name: 'oe_core_health',
                    path: '/_oe/_core/health',
                    methods: ['GET'],
                    controller: CoreHealthController::class,
                    auth: PluginAuth::None,
                    csrf: false,
                ),
            ],
        );

        $collection = $registry->routeCollection();
        $this->assertNotNull($collection->get('oe_core_health'));

        $matcher = new UrlMatcher($collection, new RequestContext(method: 'GET'));
        $params = $matcher->match('/_oe/_core/health');
        $this->assertSame(CoreHealthController::class, $params[RouteDefinition::ATTR_CONTROLLER]);
        $this->assertSame('none', $params[RouteDefinition::ATTR_AUTH]);
    }

    public function testMissingPluginPathIsSkipped(): void
    {
        $file = new EnabledPluginsFile($this->tempDir);
        $file->enable('missing', 'OpenEMR\\Does\\Not\\Exist', $this->tempDir . '/no-such-plugin');

        $registry = new PluginRegistry($file, new NullLogger(), coreRoutes: []);
        $this->assertSame([], $registry->plugins());
        $this->assertCount(0, $registry->routeDefinitions());
    }
}
