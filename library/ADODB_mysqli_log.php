<?php

/**
 * ADODB custom wrapper class to support auditing engine in main.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Kevin Yeh <kevin.y@integralemr.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2017-2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Core\OEGlobalsBag;

class ADODB_mysqli_log extends ADODB_mysqli
{
    /**
     * Whether the server ended the transaction under an inner level: a
     * deadlock or other error rolled the whole transaction back, or a
     * statement committed it implicitly. The outermost commit then rolls back
     * whatever ran since and throws, instead of committing part of the work.
     */
    private bool $transactionLost = false;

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

    /**
     * Starts a transaction, or, inside one, a level that commits or rolls back
     * with it.
     *
     * ADODB sends BEGIN on every call, and BEGIN commits a transaction that is
     * already open, so a transaction started inside another used to commit
     * the outer one's work so far and leave the rest of it autocommitting.
     * Here only the outermost level sends BEGIN. An inner level is a
     * savepoint: committing it keeps its work for the outer transaction to
     * commit, and rolling it back undoes only that work.
     *
     * Smart transactions (StartTrans) still make the begin, commit and
     * rollback calls inside them no-ops.
     *
     * @return bool always true
     */
    public function BeginTrans()
    {
        if ($this->transOff) {
            return true;
        }
        if ($this->transactionDepth() === 0) {
            $this->transactionLost = false;
            return parent::BeginTrans();
        }
        $this->transCnt = $this->transactionDepth() + 1;
        if (!$this->transactionLost && $this->ExecuteNoLog('SAVEPOINT ' . $this->savepointName()) === false) {
            // Without a savepoint this level cannot be undone on its own.
            $this->transactionLost = true;
        }
        return true;
    }

    /**
     * Commits the transaction, or, inside one, ends this level and keeps its
     * work for the outer transaction to commit.
     *
     * @param bool $ok false to roll back instead
     * @return bool always true
     * @throws RuntimeException when the server ended the transaction under an
     *         inner level; what ran since is rolled back
     */
    public function CommitTrans($ok = true)
    {
        if ($this->transOff) {
            return true;
        }
        if (!$ok) {
            return $this->RollbackTrans();
        }
        if ($this->transactionDepth() > 1) {
            $savepoint = $this->savepointName();
            $this->transCnt = $this->transactionDepth() - 1;
            if (!$this->transactionLost && $this->ExecuteNoLog('RELEASE SAVEPOINT ' . $savepoint) === false) {
                // The savepoint is gone, so the transaction it was in has ended.
                $this->transactionLost = true;
            }
            return true;
        }
        if ($this->transactionLost) {
            $this->transactionLost = false;
            parent::RollbackTrans();
            throw new RuntimeException(
                'The database transaction ended before it was committed, so its work was rolled back'
            );
        }
        return parent::CommitTrans();
    }

    /**
     * Rolls the transaction back, or, inside one, undoes only this level's
     * work and leaves the outer transaction open.
     *
     * @return bool always true
     */
    public function RollbackTrans()
    {
        if ($this->transOff) {
            return true;
        }
        if ($this->transactionDepth() > 1) {
            $savepoint = $this->savepointName();
            $this->transCnt = $this->transactionDepth() - 1;
            if (
                !$this->transactionLost
                && (
                    $this->ExecuteNoLog('ROLLBACK TO SAVEPOINT ' . $savepoint) === false
                    || $this->ExecuteNoLog('RELEASE SAVEPOINT ' . $savepoint) === false
                )
            ) {
                $this->transactionLost = true;
            }
            return true;
        }
        $this->transactionLost = false;
        return parent::RollbackTrans();
    }

    /**
     * Rolls back a transaction a request left open, and reports it.
     *
     * The server rolls back an open transaction when the connection closes,
     * but a pooled (persistent) connection stays open, and the next request's
     * BEGIN would commit what this one left. Run at shutdown.
     *
     * @return bool whether a transaction was open
     */
    public function rollbackOpenTransaction(): bool
    {
        if ($this->transactionDepth() === 0 && !$this->transOff) {
            return false;
        }
        $levels = $this->transactionDepth();
        if ($this->transOff > 0) {
            // What CompleteTrans() does: a later StartTrans() would otherwise
            // save the smart transaction's error monitor as the handler to
            // restore, and the monitor would then call itself on an error.
            $handler = $this->_oldRaiseFn;
            $this->raiseErrorFn = is_bool($handler) || is_callable($handler) ? $handler : false;
        }
        $this->transOff = 0;
        $this->transCnt = 1;
        $this->RollbackTrans();
        ServiceContainer::getLogger()->error(
            'Rolled back a database transaction left open at the end of the request',
            ['levels' => $levels]
        );
        return true;
    }

    /**
     * How many levels deep the open transaction is; 0 when none is open.
     */
    public function transactionDepth(): int
    {
        return is_int($this->transCnt) && $this->transCnt > 0 ? $this->transCnt : 0;
    }

    private function savepointName(): string
    {
        return 'openemr_level_' . $this->transactionDepth();
    }
}
