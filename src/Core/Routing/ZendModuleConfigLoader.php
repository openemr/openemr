<?php

/**
 * Loads and merges the enabled zend modules' configuration without
 * laminas-mvc's ModuleManager, so the seam can build its own containers.
 *
 * It follows the order the ModuleManager listeners use: resolve each module's
 * Module class (from Composer, else from the module paths), register its
 * autoloader config, merge its getConfig(), collect its get*Config() provider
 * output, then merge the config_glob_paths files last. It does not call
 * init() or onBootstrap(); the legacy ModulesApplication still runs those.
 *
 * Each load builds new Module instances, and the seam builds its container
 * from them, apart from the legacy one. Both share the kernel's event
 * dispatcher. No in-tree controller fetches a service that onBootstrap()
 * wires, such as the subscribers it adds to that dispatcher, so nothing
 * relies on sharing instances with the legacy container.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Core\Routing;

use Laminas\Loader\AutoloaderFactory;
use Laminas\Loader\Exception\ExceptionInterface as LoaderException;
use Laminas\Stdlib\ArrayUtils;
use Laminas\Stdlib\Glob;

final readonly class ZendModuleConfigLoader
{
    /**
     * @param array<array-key, mixed> $applicationConfig application.config.php as loaded
     * @throws \UnexpectedValueException when a module does not resolve, returns non-array config, or has autoloader config that does not load
     */
    public function load(array $applicationConfig): ZendModuleConfig
    {
        $moduleNames = $this->moduleNames($applicationConfig);
        $options = $applicationConfig['module_listener_options'] ?? null;
        $options = is_array($options) ? $options : [];
        $modulePaths = self::stringList($options['module_paths'] ?? null);
        $globPaths = self::stringList($options['config_glob_paths'] ?? null);

        $config = [];
        $providerConfig = [];
        foreach ($moduleNames as $moduleName) {
            $module = $this->resolveModule($moduleName, $modulePaths);

            if (method_exists($module, 'getAutoloaderConfig')) {
                self::registerAutoloaders(self::toArray($module->getAutoloaderConfig(), $moduleName), $moduleName);
            }
            if (method_exists($module, 'getConfig')) {
                $config = ArrayUtils::merge($config, self::toArray($module->getConfig(), $moduleName));
            }
            foreach (ZendModuleServiceScope::cases() as $scope) {
                $method = $scope->providerMethod();
                if (!method_exists($module, $method)) {
                    continue;
                }
                $providerConfig[$scope->value] = ArrayUtils::merge(
                    $providerConfig[$scope->value] ?? [],
                    self::toArray($module->{$method}(), $moduleName),
                );
            }
        }

        // ConfigListener keys glob matches by file, so a file several paths
        // match merges once, in the place it first matched.
        $files = [];
        foreach ($globPaths as $globPath) {
            foreach (array_filter(Glob::glob($globPath, Glob::GLOB_BRACE), is_string(...)) as $file) {
                $files[$file] ??= true;
            }
        }
        foreach (array_keys($files) as $file) {
            $config = ArrayUtils::merge($config, self::toArray(self::includeFile($file), $file));
        }

        // ServiceListener merges the provider methods' output first and the
        // merged config key last, so module.config.php wins on conflict.
        $scopeConfig = [];
        foreach (ZendModuleServiceScope::cases() as $scope) {
            $fromConfig = $config[$scope->value] ?? [];
            $scopeConfig[$scope->value] = ArrayUtils::merge(
                $providerConfig[$scope->value] ?? [],
                is_array($fromConfig) ? $fromConfig : [],
            );
        }

        return new ZendModuleConfig($moduleNames, $applicationConfig, $config, $scopeConfig);
    }

    /**
     * The enabled module names, in load order, read without loading any
     * module. A repeated name keeps its first place, since ModuleManager
     * skips a module it has already loaded.
     *
     * @param array<array-key, mixed> $applicationConfig application.config.php as loaded
     * @return list<string>
     */
    public function moduleNames(array $applicationConfig): array
    {
        return array_values(array_unique(self::stringList($applicationConfig['modules'] ?? null)));
    }

    /**
     * @param array<array-key, mixed> $autoloaderConfig
     * @throws \UnexpectedValueException when AutoloaderFactory rejects the config
     */
    private static function registerAutoloaders(array $autoloaderConfig, string $moduleName): void
    {
        try {
            AutoloaderFactory::factory($autoloaderConfig);
        } catch (LoaderException $e) {
            throw new \UnexpectedValueException(sprintf('Zend module "%s" autoloader config did not load', $moduleName), 0, $e);
        }
    }

    /**
     * Mirrors ModuleResolverListener: `<Name>\Module`, else the name itself as
     * a class. For modules Composer does not autoload, this also does
     * ModuleAutoloader's job of finding `<path>/<Name>/Module.php`.
     *
     * @param list<string> $modulePaths
     */
    private function resolveModule(string $moduleName, array $modulePaths): object
    {
        $class = $moduleName . '\\Module';
        if (!class_exists($class)) {
            $relative = str_replace('\\', '/', $moduleName) . '/Module.php';
            foreach ($modulePaths as $modulePath) {
                $file = rtrim($modulePath, '/') . '/' . $relative;
                if (is_file($file)) {
                    require_once $file;
                    break;
                }
            }
        }

        if (class_exists($class)) {
            return new $class();
        }
        if (class_exists($moduleName)) {
            return new $moduleName();
        }

        throw new \UnexpectedValueException(sprintf('Zend module "%s" could not be resolved', $moduleName));
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function toArray(mixed $value, string $source): array
    {
        if (is_array($value)) {
            return $value;
        }
        if ($value instanceof \Traversable) {
            return ArrayUtils::iteratorToArray($value);
        }

        throw new \UnexpectedValueException(sprintf('Zend module config from "%s" is not an array', $source));
    }

    /**
     * @return list<string>
     */
    private static function stringList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, is_string(...)));
    }

    /**
     * Includes a config file in a scope that exposes none of the loader's
     * variables. ConfigListener also reads INI, JSON, XML, and YAML; this
     * refuses them, since including one would print it.
     *
     * @throws \UnexpectedValueException when the file is not PHP
     */
    private static function includeFile(string $file): mixed
    {
        if (strtolower(pathinfo($file, PATHINFO_EXTENSION)) !== 'php') {
            throw new \UnexpectedValueException(sprintf('Zend module config "%s" is not a PHP file', $file));
        }

        return (static fn(string $path): mixed => include $path)($file);
    }
}
