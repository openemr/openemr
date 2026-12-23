<?php

/**
 * Shared autoload for OpenPGP module isolated tests.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

$openPgpSrc = dirname(__DIR__, 5) . '/interface/modules/custom_modules/oe-module-openpgp/src/';
spl_autoload_register(static function (string $class) use ($openPgpSrc): void {
    $prefix = 'OpenEMR\\Modules\\OpenPgp\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $file = $openPgpSrc . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});
