<?php

/**
 * The service containers a zend module can configure, keyed by the
 * module.config.php key that holds each one's configuration.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Core\Routing;

enum ZendModuleServiceScope: string
{
    case Services = 'service_manager';
    case Controllers = 'controllers';
    case ControllerPlugins = 'controller_plugins';
    case ViewHelpers = 'view_helpers';

    /**
     * The optional Module class method that contributes configuration to this
     * scope, as laminas-modulemanager's ServiceListener reads it.
     */
    public function providerMethod(): string
    {
        return match ($this) {
            self::Services => 'getServiceConfig',
            self::Controllers => 'getControllerConfig',
            self::ControllerPlugins => 'getControllerPluginConfig',
            self::ViewHelpers => 'getViewHelperConfig',
        };
    }
}
