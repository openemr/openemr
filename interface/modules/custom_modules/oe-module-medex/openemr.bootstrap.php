<?php

/**
 * MedEx Onboarding Module bootstrap.
 *
 * Minimal onboarding stub for OpenEMR core removal migration.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\Core\ModulesClassLoader;

/**
 * @var ModulesClassLoader $classLoader
 */
$classLoader->registerNamespaceIfNotExists(
    'OpenEMR\\Modules\\MedExOnboarding\\',
    __DIR__ . DIRECTORY_SEPARATOR . 'src'
);

/**
 * @var \Symfony\Component\EventDispatcher\EventDispatcherInterface $eventDispatcher
 */
$bootstrap = new \OpenEMR\Modules\MedExOnboarding\Bootstrap($eventDispatcher);
$bootstrap->subscribeToEvents();
