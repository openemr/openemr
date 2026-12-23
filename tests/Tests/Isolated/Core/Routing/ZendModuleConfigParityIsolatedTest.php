<?php

/**
 * Loads every in-tree zend module through laminas-mvc's own ModuleManager and
 * through ZendModuleConfigLoader, and requires the same merged config and the
 * same per-scope service config from both. Delete it with laminas-mvc.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Core\Routing;

use Laminas\ModuleManager\Listener\ServiceListener;
use Laminas\ModuleManager\ModuleManager;
use Laminas\Mvc\Service\ServiceManagerConfig;
use Laminas\ServiceManager\ServiceManager;
use Laminas\Stdlib\ArrayUtils;
use OpenEMR\Core\Routing\ZendModuleConfig;
use OpenEMR\Core\Routing\ZendModuleConfigLoader;
use OpenEMR\Core\Routing\ZendModuleServiceScope;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

#[Group('isolated')]
#[Group('core')]
final class ZendModuleConfigParityIsolatedTest extends TestCase
{
    private const CORE_MODULES = ['Laminas\\Router', 'Laminas\\Validator', 'Laminas\\Form'];

    public function testMergedConfigMatchesLaminas(): void
    {
        [$laminas, $seam] = $this->loadBoth();

        $config = $laminas->get('config');
        $this->assertIsArray($config);
        $this->assertSame(self::normalize($config), self::normalize($seam->config));
    }

    public function testRepeatedModuleNameMatchesLaminas(): void
    {
        // ModuleManager skips a module it already loaded. Merging Application
        // twice would repeat its numeric-keyed lists, such as
        // template_path_stack.
        [$laminas, $seam] = $this->loadBoth(['Application']);

        $config = $laminas->get('config');
        $this->assertIsArray($config);
        $this->assertSame(self::normalize($config), self::normalize($seam->config));
    }

    public function testServiceScopesMatchLaminas(): void
    {
        [$laminas, $seam] = $this->loadBoth();

        $listener = $laminas->get('ServiceListener');
        $this->assertInstanceOf(ServiceListener::class, $listener);
        $managers = (new \ReflectionProperty(ServiceListener::class, 'serviceManagers'))->getValue($listener);
        $this->assertIsArray($managers);

        $compared = [];
        foreach ($managers as $manager) {
            $this->assertIsArray($manager);
            $scope = ZendModuleServiceScope::tryFrom(is_string($manager['config_key'] ?? null) ? $manager['config_key'] : '');
            if (!$scope instanceof ZendModuleServiceScope) {
                continue;
            }
            $this->assertIsArray($manager['configuration'] ?? null);

            // The seam builds its own containers, so laminas-mvc's default
            // services are the one source it leaves out on purpose.
            $expected = [];
            foreach ($manager['configuration'] as $source => $sourceConfig) {
                $this->assertIsArray($sourceConfig);
                $this->assertArrayNotHasKey('configuration_classes', $sourceConfig);
                if ($source !== 'default_config') {
                    $expected = ArrayUtils::merge($expected, $sourceConfig);
                }
            }

            $this->assertSame(
                self::normalize($expected),
                self::normalize($seam->forScope($scope)),
                sprintf('The %s scope differs from laminas-mvc', $scope->value),
            );
            $compared[] = $scope;
        }

        $this->assertSame(ZendModuleServiceScope::cases(), $compared);
    }

    /**
     * @param list<string> $repeated module names to list a second time, last
     * @return array{ServiceManager, ZendModuleConfig}
     */
    private function loadBoth(array $repeated = []): array
    {
        $moduleDir = dirname(__DIR__, 5) . '/interface/modules/zend_modules/module';
        $inTree = [];
        foreach (new \DirectoryIterator($moduleDir) as $entry) {
            if ($entry->isDir() && !$entry->isDot()) {
                $inTree[] = $entry->getFilename();
            }
        }
        sort($inTree);
        // Every directory under module/ is one module, and its name is the
        // module name application.config.php would list.
        $this->assertContains('Acl', $inTree);
        $applicationConfig = [
            'modules' => [...self::CORE_MODULES, ...$inTree, ...$repeated],
            'module_listener_options' => [
                'config_glob_paths' => [dirname(__DIR__, 5) . '/interface/modules/zend_modules/config/autoload/{,*.}{global,local}.php'],
                'module_paths' => [$moduleDir],
            ],
            'service_manager' => [],
        ];

        $seam = (new ZendModuleConfigLoader())->load($applicationConfig);

        // The same steps ModulesApplication takes, short of bootstrapping.
        $laminas = new ServiceManager();
        (new ServiceManagerConfig([]))->configureServiceManager($laminas);
        $laminas->setService('ApplicationConfig', $applicationConfig);
        $laminas->setService(EventDispatcherInterface::class, new EventDispatcher());
        $moduleManager = $laminas->get('ModuleManager');
        $this->assertInstanceOf(ModuleManager::class, $moduleManager);
        $moduleManager->loadModules();

        return [$laminas, $seam];
    }

    /**
     * Closures and other objects compare by what they are, since each load
     * builds new instances.
     */
    private static function normalize(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::normalize(...), $value);
        }
        if ($value instanceof \Closure) {
            $reflection = new \ReflectionFunction($value);

            return sprintf('Closure@%s:%d', $reflection->getFileName(), $reflection->getStartLine());
        }
        if (is_object($value)) {
            return 'object:' . $value::class;
        }

        return $value;
    }
}
