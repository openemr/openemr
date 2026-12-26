<?php

/**
 * Application configuration for the Laminas (zend) modules: which modules
 * load and where they are found. See the default options and how the
 * individual module.config.php files operate at
 * https://docs.laminas.dev/laminas-mvc/services/
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Ajil P M <ajilpm@zhservices.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2014 Z&H Consultancy Services Private Limited <sam@zhservices.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

// The required application modules we need to load all the time are listed here.

use OpenEMR\Core\OEGlobalsBag;

$core_modules = [
    'Laminas\Router', // this was separated from the MVC module into it's own module.  Handles the routing layers.
    'Laminas\Validator',  // Handles validations....
    'Laminas\Form', // needed for the formHelper view plugin.
    'Application', // Main application module starting point.
    'Installer', // Handles the dynamic adding / removing of modules in the system.
    'Acl', // Handles all of the permission checks in the system.
];

// $zendConfigurationPath is loaded using ModulesApplication.php from globals.php
/** @var ?string $webRootPath */
/** @var ?string $zendConfigurationPath */
$vendor_path = !empty(OEGlobalsBag::getInstance()->getKernel()->getVendorDir()) ? OEGlobalsBag::getInstance()->getKernel()->getVendorDir() : (realpath(__DIR__) . '/../vendor');
$module_paths = [
    realpath(__DIR__) . '/../module',
    // yes this means you can install modules through composer... but you have to either include them into core modules
    // array up above
    $vendor_path
];
$plugin_modules = \OpenEMR\Core\ModulesApplication::oemr_zend_load_modules_from_db(
    $webRootPath ?? '',
    $zendConfigurationPath ?? '',
    $module_paths
);
$vendor_path = OEGlobalsBag::getInstance()->getKernel()->getVendorDir();

return [
    'modules' =>  array_merge($core_modules, $plugin_modules)
    ,'module_listener_options' =>  [
        'config_glob_paths' =>  [
            realpath(__DIR__) . '/autoload/{,*.}{global,local}.php',
        ],
        'module_paths' => $module_paths,
    ],
    'service_manager' => []
];
