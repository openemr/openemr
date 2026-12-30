<?php

/**
 * Stubs the database calls and keeps the real executeService().
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\Background;

use OpenEMR\Common\Database\TableTypes;
use OpenEMR\Services\Background\BackgroundServiceRunner;
use Psr\Log\NullLogger;

/**
 * Stubs the database calls and keeps the real executeService().
 *
 * @phpstan-import-type BackgroundServicesRow from TableTypes
 */
final class HandlerRunner extends BackgroundServiceRunner
{
    /** @var list<string> */
    public array $releasedLocks = [];

    /**
     * @param BackgroundServicesRow $service
     */
    public function __construct(private readonly array $service)
    {
        parent::__construct(new NullLogger());
    }

    /**
     * @param BackgroundServicesRow $service
     */
    public function executeHandler(array $service): void
    {
        $this->executeService($service);
    }

    protected function getServices(?string $serviceName, bool $force): array
    {
        return [$this->service];
    }

    protected function acquireLock(array $service, bool $force): ?string
    {
        return null;
    }

    protected function releaseLock(string $serviceName): void
    {
        $this->releasedLocks[] = $serviceName;
    }
}
