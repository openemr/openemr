<?php

/**
 * Stands in for the ADOdb connection: reads always work, writes work only when told to
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\Weno;

/**
 * Stands in for the ADOdb connection: reads always work, writes work only when told to.
 */
final class FakePharmacyConnection
{
    /** @var list<array{string, mixed}> */
    public array $writes = [];

    public function __construct(private readonly bool $existingRow, private readonly bool $writesSucceed)
    {
    }

    public function Execute(string $sql, mixed $inputarr = false, bool $insertNeedReturn = false): FakePharmacyRows|false
    {
        if (str_starts_with($sql, 'SELECT')) {
            return new FakePharmacyRows($this->existingRow ? ['pid' => 5] : false);
        }
        $this->writes[] = [$sql, $inputarr];
        return $this->writesSucceed ? new FakePharmacyRows(false) : false;
    }
}
