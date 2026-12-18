<?php

/**
 * Commits a plain (not smart) ADODB transaction and reports whether the
 * database accepted the COMMIT.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Database;

use ADODB_mysqli_log;

final class AdodbTransactionCommit
{
    /**
     * Does what the mysqli driver's CommitTrans() does for a plain
     * transaction, but returns false when the COMMIT statement fails. The
     * driver ignores that failure and always returns true.
     *
     * Either way the transaction count goes down and autocommit is turned
     * back on, so the connection is out of the transaction. Smart
     * transactions (StartTrans()) are the caller's to handle: there the
     * driver's commit does nothing.
     *
     * @return bool whether the transaction was committed
     */
    public static function commit(ADODB_mysqli_log $connection): bool
    {
        if (is_int($connection->transCnt) && $connection->transCnt > 0) {
            $connection->transCnt -= 1;
        }
        $committed = $connection->Execute('COMMIT') !== false;
        $connection->restoreAutocommit();

        return $committed;
    }
}
