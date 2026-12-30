<?php

/**
 * Exposes the protected command methods for integration testing.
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

use OpenEMR\Common\Command\BackgroundServicesCommand;
use OpenEMR\Services\Background\BackgroundServiceDefinition;

/**
 * Exposes the protected command methods for integration testing.
 *
 * @phpstan-import-type BackgroundServicesQueryRow from BackgroundServiceDefinition
 */
class CommandMethodExposer extends BackgroundServicesCommand
{
    public function __construct()
    {
        parent::__construct();
    }

    public function callClearLease(string $name): bool
    {
        return $this->clearLease($name);
    }

    /** @return list<BackgroundServicesQueryRow> */
    public function callFetchServices(): array
    {
        return $this->fetchServices();
    }

    /** @return list<BackgroundServicesQueryRow> */
    public function callFetchActiveServices(): array
    {
        return $this->fetchActiveServices();
    }
}
