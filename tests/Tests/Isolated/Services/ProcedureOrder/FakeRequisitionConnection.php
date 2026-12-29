<?php

/**
 * Stands in for the ADOdb connection: it knows the document categories and records updates.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\ProcedureOrder;

/**
 * Stands in for the ADOdb connection: it knows the document categories and records updates.
 */
final class FakeRequisitionConnection
{
    /** @var list<list<mixed>> the values bound to each update */
    public array $updates = [];

    /**
     * @param array<string, int> $categories
     */
    public function __construct(private readonly array $categories, private readonly bool $updatesSucceed)
    {
    }

    /**
     * @param list<mixed> $inputarr
     */
    public function Execute(string $sql, array $inputarr = []): FakeRequisitionRows|false
    {
        if (str_starts_with($sql, 'SELECT id FROM categories')) {
            $name = $inputarr[0] ?? null;
            $id = is_string($name) ? $this->categories[$name] ?? null : null;
            return new FakeRequisitionRows($id === null ? [] : [['id' => $id]]);
        }
        $this->updates[] = $inputarr;
        return $this->updatesSucceed ? new FakeRequisitionRows([]) : false;
    }
}
