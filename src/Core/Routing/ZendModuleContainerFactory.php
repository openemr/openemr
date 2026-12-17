<?php

/**
 * Builds the zend modules' ServiceManager from their merged config, without
 * laminas-mvc's ServiceManagerConfig, ModuleManager, or Application.
 *
 * The container carries the services laminas-mvc would have set that module
 * factories rely on (`config` with its `Config` alias, `ApplicationConfig`,
 * the OpenEMR event dispatcher) plus a `ControllerManager` built from the
 * merged `controllers` config.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Core\Routing;

use Laminas\ServiceManager\Factory\AbstractFactoryInterface;
use Laminas\ServiceManager\ServiceManager;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * @phpstan-type ServiceConfig array{
 *     abstract_factories?: list<class-string<AbstractFactoryInterface>|AbstractFactoryInterface>,
 *     aliases?: array<string, string>,
 *     factories?: array<array-key, mixed>,
 *     invokables?: array<string, string>,
 *     services?: array<string, object|array<array-key, mixed>>,
 *     shared?: array<string, bool>,
 *     shared_by_default?: bool,
 * }
 */
final readonly class ZendModuleContainerFactory
{
    /**
     * ServiceManager keys no in-tree module uses. The seam rejects them rather
     * than pass config it has not checked; the legacy runtime still serves
     * any module that needs them. For the same reason, `services` entries
     * must be objects or arrays, though laminas-servicemanager takes any value.
     */
    private const UNSUPPORTED_KEYS = ['delegators', 'initializers', 'lazy_services'];

    /**
     * The service name laminas-mvc registers its ControllerManager under,
     * kept so module factories that ask for it still resolve.
     */
    public const CONTROLLER_MANAGER = 'ControllerManager';

    public function create(ZendModuleConfig $moduleConfig, EventDispatcherInterface $eventDispatcher): ZendModuleServices
    {
        $services = new ServiceManager();
        $services->configure(self::serviceConfig($moduleConfig->forScope(ZendModuleServiceScope::Services)));

        $services->setService('config', $moduleConfig->config);
        $services->setAlias('Config', 'config');
        $services->setService('ApplicationConfig', $moduleConfig->applicationConfig);
        $services->setService(EventDispatcherInterface::class, $eventDispatcher);
        $controllers = new ZendControllerManager(
            $services,
            self::serviceConfig($moduleConfig->forScope(ZendModuleServiceScope::Controllers)),
        );
        $services->setService(self::CONTROLLER_MANAGER, $controllers);

        return new ZendModuleServices($services, $controllers);
    }

    /**
     * Narrows merged module config to the ServiceManager configuration shape.
     *
     * @param array<array-key, mixed> $config
     * @return ServiceConfig
     * @throws \UnexpectedValueException on a malformed or unsupported key
     */
    private static function serviceConfig(array $config): array
    {
        foreach (self::UNSUPPORTED_KEYS as $key) {
            if (array_key_exists($key, $config)) {
                throw new \UnexpectedValueException(sprintf('Zend module service config key "%s" is not supported by the seam', $key));
            }
        }

        $narrowed = [];
        if (array_key_exists('factories', $config)) {
            $narrowed['factories'] = self::arrayAt($config, 'factories');
        }
        if (array_key_exists('aliases', $config)) {
            $narrowed['aliases'] = self::stringMap($config, 'aliases');
        }
        if (array_key_exists('invokables', $config)) {
            $narrowed['invokables'] = self::stringMap($config, 'invokables');
        }
        if (array_key_exists('abstract_factories', $config)) {
            $abstractFactories = [];
            foreach (self::arrayAt($config, 'abstract_factories') as $factory) {
                if (
                    !$factory instanceof AbstractFactoryInterface
                    && !(is_string($factory) && is_a($factory, AbstractFactoryInterface::class, true))
                ) {
                    throw new \UnexpectedValueException('Zend module abstract_factories entry is not an abstract factory');
                }
                $abstractFactories[] = $factory;
            }
            $narrowed['abstract_factories'] = $abstractFactories;
        }
        if (array_key_exists('services', $config)) {
            $services = [];
            foreach (self::arrayAt($config, 'services') as $name => $service) {
                if (!is_string($name) || !(is_object($service) || is_array($service))) {
                    throw new \UnexpectedValueException('Zend module services entry is not a named object or array');
                }
                $services[$name] = $service;
            }
            $narrowed['services'] = $services;
        }
        if (array_key_exists('shared', $config)) {
            $shared = [];
            foreach (self::arrayAt($config, 'shared') as $name => $isShared) {
                if (!is_string($name) || !is_bool($isShared)) {
                    throw new \UnexpectedValueException('Zend module shared entry is not a named boolean');
                }
                $shared[$name] = $isShared;
            }
            $narrowed['shared'] = $shared;
        }
        if (array_key_exists('shared_by_default', $config)) {
            $sharedByDefault = $config['shared_by_default'];
            if (!is_bool($sharedByDefault)) {
                throw new \UnexpectedValueException('Zend module shared_by_default is not a boolean');
            }
            $narrowed['shared_by_default'] = $sharedByDefault;
        }

        return $narrowed;
    }

    /**
     * @param array<array-key, mixed> $config
     * @return array<array-key, mixed>
     */
    private static function arrayAt(array $config, string $key): array
    {
        $value = $config[$key];
        if (!is_array($value)) {
            throw new \UnexpectedValueException(sprintf('Zend module service config key "%s" is not an array', $key));
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $config
     * @return array<string, string>
     */
    private static function stringMap(array $config, string $key): array
    {
        $map = [];
        foreach (self::arrayAt($config, $key) as $name => $target) {
            if (!is_string($name) || !is_string($target)) {
                throw new \UnexpectedValueException(sprintf('Zend module service config key "%s" is not a string map', $key));
            }
            $map[$name] = $target;
        }

        return $map;
    }
}
