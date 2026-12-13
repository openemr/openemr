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
     * Commits the transaction like the mysqli driver's CommitTrans(), but
     * returns false when the COMMIT statement fails. The driver ignores
     * that failure and always returns true.
     *
     * Either way the transaction count goes down and autocommit is turned
     * back on, as the driver does. Inside a smart transaction (StartTrans())
     * this does nothing and returns true, and $ok = false rolls back
     * instead; both are left to the driver.
     *
     * @param bool $ok false rolls the transaction back instead of committing it
     * @return bool whether the transaction was committed
     */
    public function CommitTrans($ok = true)
    {
        if ($this->transOff || !$ok) {
            return parent::CommitTrans($ok);
        }

        if (is_int($this->transCnt) && $this->transCnt > 0) {
            $this->transCnt -= 1;
        }
        $committed = $this->Execute('COMMIT') !== false;
        $this->restoreAutocommit();

        return $committed;
    }

    /**
     * Turns autocommit back on when a transaction ends, as the driver does.
     */
    protected function restoreAutocommit(): void
    {
        mysqli_autocommit($this->_connectionID, true);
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
