<?php

/**
 * @package     OpenEMR Weno Module
 *
 * @author      Jerry Padgett <sjpadgett@gmail.com>
 * @author      Kofi Appiah <kkappiah@medsov.com>
 * @copyright Copyright (c) 2023 Omega Systems Group Corp <omegasystemsgroup.com>
 * @license     https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Modules\WenoModule;

/**
 * @var \OpenEMR\Core\ModulesClassLoader $classLoader
 */

$classLoader->registerNamespaceIfNotExists('OpenEMR\\Modules\\WenoModule\\', __DIR__ . DIRECTORY_SEPARATOR . 'src');

/**
 * @var \Symfony\Component\EventDispatcher\EventDispatcherInterface $eventDispatcher Injected by the OpenEMR module loader;
 */

$bootstrap = new Bootstrap($eventDispatcher);
$bootstrap->subscribeToEvents();
