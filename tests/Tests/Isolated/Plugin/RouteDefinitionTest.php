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

use InvalidArgumentException;
use OpenEMR\Plugin\PluginAuth;
use OpenEMR\Plugin\RouteDefinition;
use PHPUnit\Framework\TestCase;

final class RouteDefinitionTest extends TestCase
{
    public function testFromArrayNormalizesMethodsAndAuth(): void
    {
        $route = RouteDefinition::fromArray([
            'name' => 'derm_ai_health',
            'path' => '/_oe/derm-ai/health',
            'methods' => 'get',
            'controller' => 'HealthController',
            'auth' => 'none',
        ], 'derm-ai');

        $this->assertSame(['GET'], $route->methods);
        $this->assertSame(PluginAuth::None, $route->auth);
        $this->assertFalse($route->csrf);
        $this->assertSame('derm-ai', $route->pluginId);

        $defaults = $route->routeDefaults();
        $this->assertSame('HealthController', $defaults[RouteDefinition::ATTR_CONTROLLER]);
        $this->assertSame('none', $defaults[RouteDefinition::ATTR_AUTH]);
        $this->assertSame('0', $defaults[RouteDefinition::ATTR_CSRF]);
    }

    public function testRejectsRelativePath(): void
    {
        $this->expectException(InvalidArgumentException::class);
        RouteDefinition::fromArray([
            'name' => 'bad',
            'path' => 'relative',
            'controller' => 'X',
        ]);
    }

    public function testSessionAuthDefaultsCsrfOn(): void
    {
        $route = RouteDefinition::fromArray([
            'name' => 'cfg',
            'path' => '/_oe/derm-ai/config',
            'controller' => 'ConfigController',
            'auth' => 'session',
        ]);
        $this->assertTrue($route->csrf);
        $this->assertSame(PluginAuth::Session, $route->auth);
    }
}
