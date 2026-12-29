<?php

/**
 * Records which ADODB execute path QueryUtils used.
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
 * Records which ADODB execute path QueryUtils used.
 */
final class FakeAuditedConnection
{
    /** @var list<array{string, mixed}> */
    public array $auditedCalls = [];

    /** @var list<array{string, mixed}> */
    public array $noLogCalls = [];

    public FakeRecordSet|false $result = false;

    public string $error = 'Unknown column';

    public int $errorNumber = 1054;

    public function Execute(string $sql, mixed $inputarr = false, bool $insertNeedReturn = false): FakeRecordSet|false
    {
        $this->auditedCalls[] = [$sql, $inputarr];
        return $this->result;
    }

    public function ExecuteNoLog(string $sql, mixed $inputarr = false): FakeRecordSet|false
    {
        $this->noLogCalls[] = [$sql, $inputarr];
        return $this->result;
    }

    public function ErrorMsg(): string
    {
        return $this->error;
    }

    public function ErrorNo(): int
    {
        return $this->errorNumber;
    }
}
