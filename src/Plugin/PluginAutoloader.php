<?php

/**
 * Lightweight PSR-4 registration for enabled plugins without composer dump.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Sherwin Gaddis <sherwingaddis@gmail.com>
 * @copyright Copyright (c) 2026 Sherwin Gaddis
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Plugin;

/**
 * Registers a single PSR-4 prefix for a plugin package. Safe to call multiple
 * times for the same prefix (subsequent calls no-op once the class exists path
 * is known). Used when the plugin has no vendor/autoload.php yet.
 */
final class PluginAutoloader
{
    /** @var array<string, true> */
    private static array $registered = [];

    public static function registerPsr4(string $namespacePrefix, string $baseDir): void
    {
        $prefix = rtrim($namespacePrefix, '\\') . '\\';
        $base = rtrim($baseDir, '/\\') . DIRECTORY_SEPARATOR;
        $key = $prefix . '=>' . $base;
        if (isset(self::$registered[$key])) {
            return;
        }

        spl_autoload_register(static function (string $class) use ($prefix, $base): void {
            if (!str_starts_with($class, $prefix)) {
                return;
            }
            $relative = substr($class, strlen($prefix));
            $file = $base . str_replace('\\', DIRECTORY_SEPARATOR, $relative) . '.php';
            if (is_file($file)) {
                require_once $file;
            }
        });

        self::$registered[$key] = true;
    }

    /**
     * Read optional plugin.json autoload.psr-4 map and register each entry.
     */
    public static function registerFromPluginJson(string $pluginRoot): void
    {
        $jsonFile = rtrim($pluginRoot, '/\\') . DIRECTORY_SEPARATOR . 'plugin.json';
        if (!is_file($jsonFile)) {
            return;
        }
        $raw = file_get_contents($jsonFile);
        if ($raw === false) {
            return;
        }
        /** @var mixed $data */
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return;
        }
        $psr4 = $data['autoload']['psr-4'] ?? null;
        if (!is_array($psr4)) {
            return;
        }
        foreach ($psr4 as $ns => $dir) {
            if (!is_string($ns) || !is_string($dir)) {
                continue;
            }
            $absolute = $dir;
            if (!str_starts_with($dir, '/')) {
                $absolute = rtrim($pluginRoot, '/\\') . DIRECTORY_SEPARATOR . ltrim($dir, '/\\');
            }
            self::registerPsr4($ns, $absolute);
        }
    }
}
