<?php

/**
 * Builds zend module controllers from the merged `controllers` config,
 * standing in for laminas-mvc's ControllerManager.
 *
 * As with ControllerManager, factories receive the parent ServiceManager, so
 * a controller factory can pull module services, and it never instantiates a
 * controller class that config does not register.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Core\Routing;

use Laminas\ServiceManager\AbstractPluginManager;
use Laminas\ServiceManager\Exception\InvalidServiceException;

/**
 * @extends AbstractPluginManager<object>
 */
final class ZendControllerManager extends AbstractPluginManager
{
    /** @var bool */
    protected $autoAddInvokableClass = false;

    /**
     * Legacy controllers extend Laminas's AbstractActionController and
     * migrated ones will not, so this accepts any object. Until the seam has
     * its own base controller, ServiceManagerControllerLocator still admits
     * only AbstractActionController.
     *
     * @throws InvalidServiceException when the factory returned a non-object
     */
    public function validate(mixed $instance): void
    {
        if (is_object($instance)) {
            return;
        }

        throw new InvalidServiceException(sprintf(
            'Zend module controller factory returned %s, not an object',
            get_debug_type($instance),
        ));
    }
}
