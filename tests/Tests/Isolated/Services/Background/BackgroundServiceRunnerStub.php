<?php

/**
 * Test stub that overrides DB and execution methods.
 *
 * @package   OpenEMR
 *
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\Background;

use OpenEMR\Common\Database\TableTypes;
use OpenEMR\Services\Background\BackgroundServiceProcessSpawner;
use OpenEMR\Services\Background\BackgroundServiceRunner;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Test stub that overrides DB and execution methods.
 *
 * @phpstan-import-type BackgroundServicesRow from TableTypes
 */
class BackgroundServiceRunnerStub extends BackgroundServiceRunner
{
    /** @var list<string> */
    public array $releasedLocks = [];

    /** @var list<string> */
    public array $futureServices = [];

    public int $orchestratorLockAcquires = 0;

    public int $orchestratorLockReleases = 0;

    /**
     * @param list<BackgroundServicesRow> $services
     * @param string|null $lockFailureReason Null means lock acquired; a string is the failure reason returned to run()
     * @param (\Closure(BackgroundServicesRow): void)|null $executeCallback
     * @param bool $orchestratorLockAcquirable False simulates a second concurrent orchestrator attempt
     * @param \Throwable|null $acquireLockThrows Exception to throw from acquireLock()
     *        (simulates DB errors during lease acquire). When non-null, takes
     *        precedence over $lockFailureReason.
     */
    public function __construct(
        private readonly array $services = [],
        private readonly ?string $lockFailureReason = null,
        private readonly ?\Closure $executeCallback = null,
        ?BackgroundServiceProcessSpawner $spawner = null,
        private readonly bool $orchestratorLockAcquirable = true,
        private readonly ?\Throwable $acquireLockThrows = null,
        ?LoggerInterface $logger = null,
    ) {
        parent::__construct($logger ?? new NullLogger(), $spawner);
    }

    protected function isScheduledLater(string $name): bool
    {
        return in_array($name, $this->futureServices, true);
    }

    protected function getServices(?string $serviceName, bool $force): array
    {
        if ($serviceName !== null) {
            return array_values(array_filter(
                $this->services,
                fn(array $s): bool => $s['name'] === $serviceName,
            ));
        }
        return $this->services;
    }

    protected function acquireLock(array $service, bool $force): ?string
    {
        if ($this->acquireLockThrows !== null) {
            throw $this->acquireLockThrows;
        }
        return $this->lockFailureReason;
    }

    protected function releaseLock(string $serviceName): void
    {
        $this->releasedLocks[] = $serviceName;
    }

    protected function executeService(array $service): void
    {
        if ($this->executeCallback !== null) {
            ($this->executeCallback)($service);
        }
    }

    protected function acquireOrchestratorLock(): bool
    {
        $this->orchestratorLockAcquires++;
        return $this->orchestratorLockAcquirable;
    }

    protected function releaseOrchestratorLock(): void
    {
        $this->orchestratorLockReleases++;
    }
}
