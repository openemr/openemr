<?php

/**
 * An ADODB_mysqli_log with no database behind it: it records the transaction
 * statements it is asked to run, and fails COMMIT when told to.
 *
 * Load the mysqli driver and library/ADODB_mysqli_log.php before using it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Database;

use ADODB_mysqli_log;
use ADORecordSet;
use ADORecordSet_array;

final class StubCommitConnection extends ADODB_mysqli_log
{
    /** @var list<string> */
    public array $statements = [];

    public function __construct(private readonly bool $commitFails)
    {
        parent::__construct();
    }

    /**
     * @param string $sql
     * @param array<mixed>|bool $inputarr
     * @param mixed $insertNeedReturn
     */
    public function Execute($sql, $inputarr = false, $insertNeedReturn = false): ADORecordSet|false
    {
        $this->statements[] = $sql;
        if ($sql === 'COMMIT' && $this->commitFails) {
            return false;
        }
        return new ADORecordSet_array(-1);
    }

    // The stub has no mysqli connection, so it skips everything the driver
    // does on one: setting autocommit when a transaction begins or ends.

    protected function restoreAutocommit(): void
    {
    }

    public function BeginTrans(): bool
    {
        $this->transCnt = $this->transactionCount() + 1;
        $this->Execute('BEGIN');
        return true;
    }

    public function RollbackTrans(): bool
    {
        $this->transCnt = max(0, $this->transactionCount() - 1);
        $this->Execute('ROLLBACK');
        return true;
    }

    private function transactionCount(): int
    {
        return is_int($this->transCnt) ? $this->transCnt : 0;
    }
}
