<?php

/**
 * Result rows for the fake requisition connection
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\ProcedureOrder;

final class FakeRequisitionRows
{
    public bool $EOF = false;

    /**
     * @param list<array<string, int>> $rows
     */
    public function __construct(private array $rows)
    {
    }

    /**
     * @return array<string, int>|false
     */
    public function FetchRow(): array|false
    {
        $row = array_shift($this->rows);
        $this->EOF = $row === null;
        return $row ?? false;
    }
}
