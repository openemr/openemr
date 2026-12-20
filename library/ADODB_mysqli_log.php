<?php

/**
 * ADODB custom wrapper class to support auditing engine in main.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Kevin Yeh <kevin.y@integralemr.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2017 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Core\OEGlobalsBag;

class ADODB_mysqli_log extends ADODB_mysqli
{
    private bool $commitFailed = false;
    private bool $completingTransaction = false;

    /**
     * @param mixed $autoComplete Matches the untyped ADODB method.
     * @return bool
     */
    public function CompleteTrans($autoComplete = true)
    {
        // The mysqli driver's CommitTrans() returns true even when COMMIT fails.
        $this->completingTransaction = true;
        try {
            $completed = parent::CompleteTrans($autoComplete);
            if ($this->commitFailed) {
                $this->_transOK = false;
                return false;
            }

            return $completed === true;
        } finally {
            $this->completingTransaction = false;
            $this->commitFailed = false;
        }
    }

    /**
     * ADODB Execute function wrapper to ensure proper auditing in OpenEMR.
     *
     * @param  string  $sql         query
     * @param  array|bool $inputarr    binded variables array (optional)
     * @return ADORecordSet|false   returns false if error
     */
    public function Execute($sql, $inputarr = false, $insertNeedReturn = false)
    {
        $retval = parent::Execute($sql, $inputarr);
        if ($this->completingTransaction && $retval === false && $sql === 'COMMIT') {
            $this->commitFailed = true;
        }
        if ($retval === false) {
            $outcome = false;
            // Stash the error into last_mysql_error so it doesn't get clobbered when
            // we insert into the audit log.
            OEGlobalsBag::getInstance()->set('last_mysql_error', $this->ErrorMsg());

            // Last error no
            OEGlobalsBag::getInstance()->set('last_mysql_error_no', $this->ErrorNo());
        } else {
            $outcome = true;
        }

        // Stash the insert ID into lastidado so it doesn't get clobbered when
        // we insert into the audit log.
        if ($insertNeedReturn) {
            OEGlobalsBag::getInstance()->set('lastidado', $this->Insert_ID());
        }

        // Skip SQL audit logging if $skipAuditLog is set (e.g., health checks)
        global $skipAuditLog;
        if (empty($skipAuditLog)) {
            EventAuditLogger::getInstance()->auditSQLEvent($sql, $outcome, $inputarr);
        }
        return $retval;
    }

    /**
     * ADODB Execute function wrapper to skip auditing in OpenEMR.
     *
     * Bypasses the OpenEMR auditing engine.
     *
     * @param string $sql query
     * @param array|bool $inputarr binded variables array (optional)
     * @return ADORecordSet|false false if error
     */
    public function ExecuteNoLog($sql, $inputarr = false)
    {
        return parent::Execute($sql, $inputarr);
    }
}
