<?php

/**
 * Module entry point, run by the OpenEMR module loader when the module is enabled.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\EhiImporter;

use OpenEMR\Core\ModulesClassLoader;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * @var ModulesClassLoader $classLoader Injected by the OpenEMR module loader
 * @var EventDispatcherInterface $eventDispatcher Injected by the OpenEMR module loader
 */
$classLoader->registerNamespaceIfNotExists('OpenEMR\\Modules\\EhiImporter\\', __DIR__ . DIRECTORY_SEPARATOR . 'src');

(new Bootstrap($eventDispatcher))->subscribeToEvents();
