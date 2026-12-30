<?php

/**
 * Minimal stand-in for ADORecordSet.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Database;

/**
 * Minimal stand-in for ADORecordSet.
 */
final class FakeRecordSet
{
    public bool $EOF;

    /**
     * @param list<array<string, mixed>> $rows
     */
    public function __construct(private array $rows)
    {
        $this->EOF = $rows === [];
    }

    /**
     * @return array<string, mixed>|false
     */
    public function FetchRow(): array|false
    {
        $row = array_shift($this->rows);
        $this->EOF = $this->rows === [];
        return $row ?? false;
    }
}
