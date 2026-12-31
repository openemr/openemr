<?php

/**
 * Test double for BackgroundServiceProcessSpawner that returns canned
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

use OpenEMR\Services\Background\BackgroundServiceProcessSpawner;

/**
 * Test double for BackgroundServiceProcessSpawner that returns canned
 * per-service statuses from a fixture map and records each invocation.
 *
 * Tests use this to exercise the run-all-due orchestrator without
 * spawning actual PHP subprocesses.
 */
class RecordingSpawner implements BackgroundServiceProcessSpawner
{
    /** @var list<string> */
    public array $spawnedNames = [];

    /** @var list<bool> */
    public array $forceArgs = [];

    /** @var list<int> */
    public array $timeoutArgs = [];

    /**
     * @param array<string, string> $statusByName
     */
    public function __construct(private readonly array $statusByName)
    {
    }

    public function spawn(string $name, bool $force, int $timeoutSeconds): array
    {
        $this->spawnedNames[] = $name;
        $this->forceArgs[] = $force;
        $this->timeoutArgs[] = $timeoutSeconds;
        return ['name' => $name, 'status' => $this->statusByName[$name] ?? 'error'];
    }
}
