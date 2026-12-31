<?php

/**
 * Exposes the protected acquireLock/releaseLock methods for testing.
 *
 * @package   OpenEMR
 *
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Background;

use OpenEMR\Common\Database\TableTypes;
use OpenEMR\Services\Background\BackgroundServiceRunner;

/**
 * Exposes the protected acquireLock/releaseLock methods for testing.
 *
 * @phpstan-import-type BackgroundServicesRow from TableTypes
 */
class LeaseExposingRunner extends BackgroundServiceRunner
{
    public function callIsScheduledLater(string $name): bool
    {
        return parent::isScheduledLater($name);
    }

    /**
     * @param BackgroundServicesRow $service
     */
    public function callAcquireLock(array $service, bool $force): ?string
    {
        return $this->acquireLock($service, $force);
    }

    public function callReleaseLock(string $serviceName): void
    {
        $this->releaseLock($serviceName);
    }
}
