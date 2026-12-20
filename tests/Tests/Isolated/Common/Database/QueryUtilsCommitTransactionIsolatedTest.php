<?php

/**
 * Isolated tests that a failed COMMIT is reported: ADODB_mysqli_log::CommitTrans()
 * returns false for it, and QueryUtils::inTransaction() throws. A stub connection stands in for the database.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Database;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use PHPUnit\Framework\TestCase;

final class QueryUtilsCommitTransactionIsolatedTest extends TestCase
{
    private mixed $savedAdodb = null;

    private bool $hadAdodb = false;

    public static function setUpBeforeClass(): void
    {
        // QueryUtils loads sql.inc.php on first use; this keeps it from connecting.
        if (!defined('OPENEMR_STATIC_ANALYSIS')) {
            define('OPENEMR_STATIC_ANALYSIS', true);
        }
        $root = dirname(__DIR__, 5);
        require_once $root . '/vendor/adodb/adodb-php/drivers/adodb-mysqli.inc.php';
        require_once $root . '/library/ADODB_mysqli_log.php';
    }

    protected function setUp(): void
    {
        $this->hadAdodb = array_key_exists('adodb', $GLOBALS);
        $this->savedAdodb = $GLOBALS['adodb'] ?? null;
        unset($GLOBALS['last_mysql_error'], $GLOBALS['last_mysql_error_no']);
    }

    protected function tearDown(): void
    {
        if ($this->hadAdodb) {
            $GLOBALS['adodb'] = $this->savedAdodb;
        } else {
            unset($GLOBALS['adodb']);
        }
        unset($GLOBALS['last_mysql_error'], $GLOBALS['last_mysql_error_no']);
    }

    public function testCommitTransReturnsTrueAndLeavesTheTransactionWhenCommitSucceeds(): void
    {
        $connection = $this->connection(commitFails: false);
        $connection->transCnt = 1;

        $this->assertTrue($connection->CommitTrans());
        $this->assertSame(['COMMIT'], $connection->statements);
        $this->assertSame(0, $connection->transCnt);
    }

    public function testCommitTransReturnsFalseAndLeavesTheTransactionWhenCommitFails(): void
    {
        $connection = $this->connection(commitFails: true);
        $connection->transCnt = 1;

        $this->assertFalse($connection->CommitTrans());
        $this->assertSame(['COMMIT'], $connection->statements);
        $this->assertSame(0, $connection->transCnt);
    }

    public function testCommitTransInsideASmartTransactionDoesNothing(): void
    {
        $connection = $this->connection(commitFails: true);
        $connection->transOff = 1;
        $connection->transCnt = 1;

        $this->assertTrue($connection->CommitTrans());
        $this->assertSame([], $connection->statements);
        $this->assertSame(1, $connection->transCnt);
    }

    public function testInTransactionThrowsWhenItsCommitFailsAfterTheActionReturns(): void
    {
        $connection = $this->useConnection(commitFails: true);
        $GLOBALS['last_mysql_error'] = 'MySQL server has gone away';
        $GLOBALS['last_mysql_error_no'] = 2006;
        $ran = false;

        $caught = null;
        try {
            QueryUtils::inTransaction(function () use (&$ran): string {
                $ran = true;
                return 'done';
            });
        } catch (SqlQueryException $e) {
            $caught = $e;
        }

        $this->assertTrue($ran);
        $this->assertInstanceOf(SqlQueryException::class, $caught);
        $this->assertSame('COMMIT', $caught->getSqlStatement());
        $this->assertSame('MySQL server has gone away', $caught->sqlError);
        $this->assertSame(2006, $caught->getCode());
        $this->assertSame(['BEGIN', 'COMMIT', 'ROLLBACK'], $connection->statements);
        $this->assertFalse(QueryUtils::isInTransaction());
    }

    public function testInTransactionReturnsTheActionsValueWhenItsCommitSucceeds(): void
    {
        $connection = $this->useConnection(commitFails: false);

        $result = new \stdClass();

        $this->assertSame($result, QueryUtils::inTransaction(static fn (): \stdClass => $result));
        $this->assertSame(['BEGIN', 'COMMIT'], $connection->statements);
        $this->assertFalse(QueryUtils::isInTransaction());
    }

    private function useConnection(bool $commitFails): StubCommitConnection
    {
        $connection = $this->connection($commitFails);
        $GLOBALS['adodb'] = ['db' => $connection];
        return $connection;
    }

    private function connection(bool $commitFails): StubCommitConnection
    {
        return new StubCommitConnection($commitFails);
    }
}
