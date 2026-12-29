<?php

/**
 * Background task manager stub for the telemetry tests
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Telemetry;

use OpenEMR\Telemetry\BackgroundTaskManager;

class BackgroundTaskManagerStub extends BackgroundTaskManager
{
    private $mockFetchSingleValue;
    private $lastSql = '';
    private $lastBinds = [];

    public function setMockFetchSingleValue($value): void
    {
        $this->mockFetchSingleValue = $value;
    }

    public function getLastSql(): string
    {
        return $this->lastSql;
    }

    public function getLastBinds(): array
    {
        return $this->lastBinds;
    }

    protected function fetchSingleValue($sqlStatement, $column, $binds = [])
    {
        $this->lastSql = $sqlStatement;
        $this->lastBinds = $binds;
        return $this->mockFetchSingleValue;
    }

    protected function fetchRecordsNoLog($sqlStatement, $binds): array
    {
        $this->lastSql = $sqlStatement;
        $this->lastBinds = $binds;
        return [];
    }
}
