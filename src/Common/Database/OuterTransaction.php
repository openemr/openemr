<?php

/**
 * An outer transaction that is begun and completed in separate statements, for legacy
 * procedural code too long to pass to QueryUtils::inOuterTransaction() as one callback.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Database;

/**
 * Begun by QueryUtils::beginOuterTransaction(). Like inOuterTransaction(), it uses ADODB's
 * smart transactions, so the transactions that the code in between starts (inTransaction(),
 * inOuterTransaction(), startTransaction() and so on) join this one instead of committing it.
 *
 * complete() commits everything written since it began. If the request ends first (an
 * uncaught exception, or legacy code that calls exit() on a database error), the transaction
 * is rolled back at shutdown. The connection may be persistent, so an open transaction
 * can't be left for the closing connection to roll back.
 */
final class OuterTransaction
{
    private bool $open = true;

    /**
     * @internal use QueryUtils::beginOuterTransaction()
     */
    public function __construct(private readonly \ADOConnection $database)
    {
        $database->StartTrans();
        register_shutdown_function($this->rollBackIfOpen(...));
    }

    /**
     * Commits the transaction, or rolls it back if a database error or a failed inner
     * transaction marked it as failed; then throws.
     *
     * @throws \RuntimeException when the transaction was rolled back
     */
    public function complete(): void
    {
        $this->end();
        if ($this->database->CompleteTrans() !== true) {
            throw new \RuntimeException('The transaction was rolled back after a database error');
        }
    }

    public function rollBack(): void
    {
        $this->end();
        $this->database->FailTrans();
        $this->database->CompleteTrans();
    }

    private function rollBackIfOpen(): void
    {
        if ($this->open) {
            $this->rollBack();
        }
    }

    private function end(): void
    {
        if (!$this->open) {
            throw new \LogicException('The transaction has already ended');
        }
        $this->open = false;
    }
}
