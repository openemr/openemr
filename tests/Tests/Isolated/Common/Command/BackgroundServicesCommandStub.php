<?php

/**
 * Stub that provides fixture data instead of hitting the database.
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

use OpenEMR\Common\Command\BackgroundServicesCommand;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\Background\BackgroundServiceDefinition;
use OpenEMR\Services\Background\BackgroundServiceRunner;

/**
 * Stub that provides fixture data instead of hitting the database.
 *
 * @phpstan-import-type BackgroundServicesQueryRow from BackgroundServiceDefinition
 */
class BackgroundServicesCommandStub extends BackgroundServicesCommand
{
    public ?BackgroundServiceRunnerFixture $runner = null;

    /** @var list<string> */
    public array $unlockedServices = [];

    /**
     * @param list<BackgroundServicesQueryRow> $services
     * @param list<array{name: string, status: string}> $runnerResults
     */
    public function __construct(
        private readonly array $services = [],
        private readonly array $runnerResults = [],
    ) {
        parent::__construct();
        $this->setGlobalsBag(new OEGlobalsBag(['fileroot' => '/var/www/openemr']));
    }

    protected function fetchServices(): array
    {
        return $this->services;
    }

    protected function fetchActiveServices(): array
    {
        return array_values(array_filter(
            $this->services,
            fn(array $s): bool => (int) $s['active'] !== 0 && (int) $s['execute_interval'] > 0,
        ));
    }

    protected function createRunner(): BackgroundServiceRunner
    {
        $this->runner ??= new BackgroundServiceRunnerFixture($this->runnerResults);
        return $this->runner;
    }

    protected function clearLease(string $name): bool
    {
        $exists = array_filter($this->services, fn(array $s): bool => $s['name'] === $name);
        if ($exists === []) {
            return false;
        }
        $this->unlockedServices[] = $name;
        return true;
    }
}
