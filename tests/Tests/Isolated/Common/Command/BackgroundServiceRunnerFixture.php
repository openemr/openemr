<?php

/**
 * Runner fixture that returns a canned results array without touching the DB.
 *
 * @package   OpenEMR
 *
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Command;

use OpenEMR\Services\Background\BackgroundServiceRunner;

/**
 * Runner fixture that returns a canned results array without touching the DB.
 *
 * Records the arguments of the last run() call so tests can assert that the
 * command layer forwarded them correctly (e.g., dropping --force when no
 * --name was given).
 */
class BackgroundServiceRunnerFixture extends BackgroundServiceRunner
{
    public ?string $lastServiceName = null;

    public ?bool $lastForce = null;

    /**
     * @param list<array{name: string, status: string}> $results
     */
    public function __construct(private readonly array $results)
    {
    }

    public function run(?string $serviceName = null, bool $force = false): array
    {
        $this->lastServiceName = $serviceName;
        $this->lastForce = $force;
        return $this->results;
    }
}
