<?php

/**
 * Discovers enabled plugins and loads their declarative routes.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Sherwin Gaddis <sherwingaddis@gmail.com>
 * @copyright Copyright (c) 2026 Sherwin Gaddis
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Plugin;

use Psr\Log\LoggerInterface;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Throwable;

/**
 * Reads the tenant `plugins.enabled.php` file, instantiates each
 * {@see PluginInterface}, and builds a Symfony {@see RouteCollection}.
 *
 * Does not open the database. Missing or broken plugins are skipped and logged
 * so a single bad module cannot take down the front controller.
 */
final class PluginRegistry
{
    /** @var list<PluginInterface>|null */
    private ?array $plugins = null;

    public function __construct(
        private readonly EnabledPluginsFile $enabledPluginsFile,
        private readonly LoggerInterface $logger,
        private readonly string $installRoot = '',
        /** @var list<RouteDefinition> Core-owned modern routes (canaries, etc.) */
        private readonly array $coreRoutes = [],
    ) {
    }

    /**
     * @return list<PluginInterface>
     */
    public function plugins(): array
    {
        if ($this->plugins !== null) {
            return $this->plugins;
        }

        $loaded = [];
        foreach ($this->enabledPluginsFile->read() as $entry) {
            $class = $entry['class'];
            $path = $this->resolvePluginPath($entry['path']);

            if (!is_dir($path)) {
                $this->logger->warning('Enabled plugin path missing; skipping', [
                    'id' => $entry['id'],
                    'path' => $path,
                ]);
                continue;
            }

            $autoload = $path . '/vendor/autoload.php';
            if (is_file($autoload)) {
                require_once $autoload;
            }

            // Prefer plugin.json PSR-4; fall back to namespace => src/.
            PluginAutoloader::registerFromPluginJson($path);
            if (!class_exists($class) && str_contains($class, '\\')) {
                $src = $path . '/src';
                if (is_dir($src)) {
                    PluginAutoloader::registerPsr4(
                        self::guessNamespacePrefix($class),
                        $src
                    );
                }
            }

            if (!class_exists($class)) {
                $this->logger->warning('Enabled plugin class not loadable; skipping', [
                    'id' => $entry['id'],
                    'class' => $class,
                ]);
                continue;
            }

            try {
                $plugin = new $class();
            } catch (Throwable $e) {
                $this->logger->error('Failed instantiating plugin', [
                    'id' => $entry['id'],
                    'class' => $class,
                    'exception' => $e,
                ]);
                continue;
            }

            if (!$plugin instanceof PluginInterface) {
                $this->logger->warning('Plugin class does not implement PluginInterface; skipping', [
                    'id' => $entry['id'],
                    'class' => $class,
                ]);
                continue;
            }

            if ($plugin->id() !== $entry['id']) {
                $this->logger->notice('Plugin id mismatch between enable file and class', [
                    'enable_id' => $entry['id'],
                    'class_id' => $plugin->id(),
                ]);
            }

            $loaded[] = $plugin;
        }

        $this->plugins = $loaded;
        return $this->plugins;
    }

    /**
     * Absolute paths to plugin `config/services.php` files that exist.
     *
     * @return list<string>
     */
    public function serviceDefinitionPaths(): array
    {
        $paths = [];
        foreach ($this->plugins() as $plugin) {
            $services = $plugin->servicesPath();
            if ($services !== null && is_file($services)) {
                $paths[] = $services;
            }
        }
        return $paths;
    }

    /**
     * @return list<RouteDefinition>
     */
    public function routeDefinitions(): array
    {
        $definitions = $this->coreRoutes;

        foreach ($this->plugins() as $plugin) {
            $routesFile = $plugin->routesPath();
            if ($routesFile === null || !is_file($routesFile)) {
                continue;
            }

            /** @var mixed $raw */
            $raw = require $routesFile;
            if (!is_array($raw)) {
                $this->logger->warning('Plugin routes.php did not return an array', [
                    'plugin' => $plugin->id(),
                    'file' => $routesFile,
                ]);
                continue;
            }

            foreach ($raw as $row) {
                if (!is_array($row)) {
                    continue;
                }
                try {
                    $definitions[] = RouteDefinition::fromArray($row, $plugin->id());
                } catch (Throwable $e) {
                    $this->logger->error('Invalid plugin route definition', [
                        'plugin' => $plugin->id(),
                        'exception' => $e,
                    ]);
                }
            }
        }

        return $definitions;
    }

    public function routeCollection(): RouteCollection
    {
        $collection = new RouteCollection();
        foreach ($this->routeDefinitions() as $definition) {
            $route = new Route(
                path: $definition->path,
                defaults: $definition->routeDefaults(),
                methods: $definition->methods,
            );
            $collection->add($definition->name, $route);
        }
        return $collection;
    }

    /**
     * Derive a PSR-4 prefix ending at the module root namespace.
     * e.g. OpenEMR\\Modules\\DermAi\\DermAiPlugin -> OpenEMR\\Modules\\DermAi\\
     */
    private static function guessNamespacePrefix(string $class): string
    {
        $parts = explode('\\', $class);
        array_pop($parts); // class short name
        return implode('\\', $parts) . '\\';
    }

    /**
     * Accept absolute paths or paths relative to the OpenEMR install root so the
     * same plugins.enabled.php works on host and in containers.
     */
    private function resolvePluginPath(string $path): string
    {
        if ($path !== '' && $path[0] === '/') {
            if (is_dir($path)) {
                return $path;
            }
            // Host absolute path may not exist in-container; try install-relative tail.
            if ($this->installRoot !== '' && str_contains($path, '/interface/modules/')) {
                $tail = substr($path, (int) strpos($path, '/interface/modules/'));
                $candidate = rtrim($this->installRoot, '/\\') . $tail;
                if (is_dir($candidate)) {
                    return $candidate;
                }
            }
            return $path;
        }

        if ($this->installRoot === '') {
            return $path;
        }

        return rtrim($this->installRoot, '/\\') . '/' . ltrim($path, '/\\');
    }
}
