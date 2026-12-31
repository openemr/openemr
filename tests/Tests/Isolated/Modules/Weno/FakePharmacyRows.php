<?php

/**
 * Result rows from the fake pharmacy connection
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\Weno;

final readonly class FakePharmacyRows
{
    public bool $EOF;

    /**
     * @param array<string, int>|false $row
     */
    public function __construct(private array|false $row)
    {
        $this->EOF = $row === false;
    }

    /**
     * @return array<string, int>|false
     */
    public function FetchRow(): array|false
    {
        return $this->row;
    }
}
