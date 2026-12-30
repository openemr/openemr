<?php

/**
 * The containers the seam builds for the zend modules, typed so callers need
 * not pull them back out of the ServiceManager and narrow them.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Core\Routing;

use Laminas\ServiceManager\ServiceManager;

final readonly class ZendModuleServices
{
    public function __construct(
        public ServiceManager $services,
        public ZendControllerManager $controllers,
    ) {
    }
}
