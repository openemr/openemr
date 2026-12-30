<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Core\Routing;

use OpenEMR\Core\Routing\ZendModuleConfigLoader;
use OpenEMR\Core\Routing\ZendModuleServiceScope;
use OpenEMR\Tests\Isolated\Core\Routing\Fixture\ClassNamedModule;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('core')]
final class ZendModuleConfigLoaderIsolatedTest extends TestCase
{
    private const FIXTURE_NAMESPACE = 'OpenEMR\\Tests\\Isolated\\Core\\Routing\\Fixture\\';

    public function testMergesGlobConfigOverModuleConfig(): void
    {
        $config = (new ZendModuleConfigLoader())->load([
            'modules' => [self::FIXTURE_NAMESPACE . 'ConfigModule'],
            'module_listener_options' => [
                'config_glob_paths' => [__DIR__ . '/Fixture/config/autoload/{,*.}{global,local}.php'],
            ],
        ]);

        // local.php merges after global.php, and both after the module.
        $this->assertSame(
            ['source' => 'local', 'list' => ['module', 'local']],
            $config->config['fixture'],
        );
        $this->assertSame([self::FIXTURE_NAMESPACE . 'ConfigModule'], $config->moduleNames);
    }

    public function testMergesAFileSeveralGlobPathsMatchOnce(): void
    {
        $config = (new ZendModuleConfigLoader())->load([
            'modules' => [self::FIXTURE_NAMESPACE . 'ConfigModule'],
            'module_listener_options' => [
                'config_glob_paths' => [
                    __DIR__ . '/Fixture/config/autoload/{,*.}{global,local}.php',
                    __DIR__ . '/Fixture/config/autoload/local.php',
                ],
            ],
        ]);

        $this->assertSame(
            ['source' => 'local', 'list' => ['module', 'local']],
            $config->config['fixture'],
        );
    }

    public function testNonPhpGlobMatchThrowsWithoutPrintingIt(): void
    {
        $this->expectOutputString('');
        $this->expectException(\UnexpectedValueException::class);
        (new ZendModuleConfigLoader())->load([
            'modules' => [],
            'module_listener_options' => [
                'config_glob_paths' => [__DIR__ . '/Fixture/config/json/*.json'],
            ],
        ]);
    }

    public function testConfigKeyOverridesProviderMethodForEachScope(): void
    {
        $config = (new ZendModuleConfigLoader())->load([
            'modules' => [self::FIXTURE_NAMESPACE . 'ConfigModule'],
        ]);

        $this->assertSame(
            ['fixture.precedence' => 'config-key', 'fixture.provider-only' => 'provider'],
            $config->forScope(ZendModuleServiceScope::Services)['services'] ?? null,
        );
        $this->assertSame(
            ['services' => ['fixtureHelper' => 'provider']],
            $config->forScope(ZendModuleServiceScope::ViewHelpers),
        );
        $this->assertArrayHasKey('services', $config->forScope(ZendModuleServiceScope::Controllers));
        $this->assertSame([], $config->forScope(ZendModuleServiceScope::ControllerPlugins));
    }

    public function testRequiresModuleFromModulePathAndRegistersItsAutoloader(): void
    {
        $config = (new ZendModuleConfigLoader())->load([
            'modules' => ['SeamPathFixture'],
            'module_listener_options' => [
                'module_paths' => [__DIR__ . '/Fixture/missing', __DIR__ . '/Fixture/modules/module/'],
            ],
        ]);

        $this->assertSame(['seam_path_fixture' => true], $config->config);
        $this->assertTrue(class_exists(\SeamPathFixture\Autoloaded::class));
    }

    public function testResolvesModuleNamedByItsOwnClass(): void
    {
        $config = (new ZendModuleConfigLoader())->load(['modules' => [ClassNamedModule::class]]);

        $this->assertSame(['class_named' => true], $config->config);
    }

    public function testAcceptsTraversableConfig(): void
    {
        $config = (new ZendModuleConfigLoader())->load([
            'modules' => [self::FIXTURE_NAMESPACE . 'TraversableModule'],
        ]);

        $this->assertSame(['traversable' => 'yes'], $config->config);
    }

    public function testUnresolvableModuleThrows(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        (new ZendModuleConfigLoader())->load(['modules' => ['NoSuchSeamModule']]);
    }

    public function testNonArrayModuleConfigThrows(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        (new ZendModuleConfigLoader())->load([
            'modules' => [self::FIXTURE_NAMESPACE . 'NonArrayModule'],
        ]);
    }

    public function testAutoloaderConfigThatDoesNotLoadThrows(): void
    {
        // AutoloaderFactory throws an \InvalidArgumentException, which the
        // front controller's fallback would not catch.
        $this->expectException(\UnexpectedValueException::class);
        (new ZendModuleConfigLoader())->load([
            'modules' => [self::FIXTURE_NAMESPACE . 'BadAutoloaderModule'],
        ]);
    }

    public function testNonArrayGlobConfigThrows(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        (new ZendModuleConfigLoader())->load([
            'modules' => [],
            'module_listener_options' => [
                'config_glob_paths' => [__DIR__ . '/Fixture/modules/module/NonArrayConfig/config/*.php'],
            ],
        ]);
    }

    public function testMalformedApplicationConfigLoadsNothing(): void
    {
        $config = (new ZendModuleConfigLoader())->load([
            'modules' => 'not-a-list',
            'module_listener_options' => 'not-an-array',
        ]);

        $this->assertSame([], $config->moduleNames);
        $this->assertSame([], $config->config);
        $this->assertSame([], $config->forScope(ZendModuleServiceScope::Services));
    }

    public function testLoadsTheCoreModulesFromTheRealTree(): void
    {
        $modulesDir = dirname(__DIR__, 5) . '/interface/modules/zend_modules/module';
        $config = (new ZendModuleConfigLoader())->load([
            'modules' => ['Laminas\\Router', 'Laminas\\Validator', 'Laminas\\Form', 'Application', 'Installer', 'Acl'],
            'module_listener_options' => ['module_paths' => [$modulesDir]],
        ]);

        $controllers = $config->forScope(ZendModuleServiceScope::Controllers)['factories'] ?? null;
        $this->assertIsArray($controllers);
        $this->assertArrayHasKey(\Application\Controller\IndexController::class, $controllers);
        $this->assertArrayHasKey(\Acl\Controller\AclController::class, $controllers);
        // Acl contributes AclTable through getServiceConfig(), not module.config.php.
        $services = $config->forScope(ZendModuleServiceScope::Services)['factories'] ?? null;
        $this->assertIsArray($services);
        $this->assertArrayHasKey(\Acl\Model\AclTable::class, $services);
        // Laminas\Form contributes its view helpers.
        $this->assertArrayHasKey('aliases', $config->forScope(ZendModuleServiceScope::ViewHelpers));
    }
}
