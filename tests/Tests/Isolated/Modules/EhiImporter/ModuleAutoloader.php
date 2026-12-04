<?php

/**
 * Loads the EHI importer module's classes in isolated tests. The module loader
 * registers them only when the module is enabled, which tests never are.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\EhiImporter;

final class ModuleAutoloader
{
    private const PREFIX = 'OpenEMR\\Modules\\EhiImporter\\';

    private static bool $registered = false;

    public static function register(): void
    {
        if (self::$registered) {
            return;
        }
        $source = dirname(__DIR__, 5) . '/interface/modules/custom_modules/oe-module-ehi-importer/src/';
        if (!is_dir($source)) {
            throw new \RuntimeException('EHI importer module source not found at ' . $source);
        }
        spl_autoload_register(static function (string $class) use ($source): void {
            if (!str_starts_with($class, self::PREFIX)) {
                return;
            }
            $file = $source . str_replace('\\', '/', substr($class, strlen(self::PREFIX))) . '.php';
            if (is_file($file)) {
                require_once $file;
            }
        });
        self::$registered = true;
    }
}
