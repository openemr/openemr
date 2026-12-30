<?php

/**
 * Database tests that a COMMIT on a lost connection throws from
 * QueryUtils::inTransaction() and inOuterTransaction()
 * instead of returning as if the writes were saved, and that the connection
 * is left out of the transaction.
 *
 * Each test runs on a connection of its own, put in place of the application
 * connection and killed before the commit, so the application connection
 * stays usable for the tests that follow.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Common\Database;

use ADODB_mysqli_log;
use OpenEMR\BC\DatabaseConnectionFactory;
use OpenEMR\BC\DatabaseConnectionOptions;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\TestCase;

final class QueryUtilsCommitFailureTest extends TestCase
{
    // A temporary table belongs to the connection that made it, and creating
    // one doesn't commit an open transaction.
    private const TABLE = 'query_utils_commit_failure_test';

    /** @var array<array-key, mixed> */
    private array $adodbGlobal;

    private ADODB_mysqli_log $application;

    private ADODB_mysqli_log $doomed;

    protected function setUp(): void
    {
        $adodbGlobal = OEGlobalsBag::getInstance()->get('adodb');
        $this->assertIsArray($adodbGlobal);
        $this->adodbGlobal = $adodbGlobal;
        $application = $adodbGlobal['db'] ?? null;
        $this->assertInstanceOf(ADODB_mysqli_log::class, $application);
        $this->application = $application;

        // @phpstan-ignore staticMethod.deprecatedClass (the test needs a second connection it can kill)
        $this->doomed = DatabaseConnectionFactory::createAdodb(
            DatabaseConnectionOptions::forSite(OEGlobalsBag::getInstance()->getString('OE_SITE_DIR')),
        );
        // sql.inc.php sets this on the application connection.
        $this->doomed->SetFetchMode(ADODB_FETCH_ASSOC);
        $this->doomed->ExecuteNoLog(
            'CREATE TEMPORARY TABLE `' . self::TABLE . '` (`value` VARCHAR(20) NOT NULL) ENGINE=InnoDB',
        );
        OEGlobalsBag::getInstance()->set('adodb', ['db' => $this->doomed] + $this->adodbGlobal);
    }

    protected function tearDown(): void
    {
        OEGlobalsBag::getInstance()->set('adodb', $this->adodbGlobal);
        $this->doomed->Close();
    }

    public function testInTransactionThrowsWhenTheConnectionIsLostBeforeItCommits(): void
    {
        $caught = null;
        try {
            QueryUtils::inTransaction(function (): void {
                $this->insert('lost');
                $this->killDoomedConnection();
            });
        } catch (SqlQueryException $e) {
            $caught = $e;
        }

        $this->assertInstanceOf(SqlQueryException::class, $caught);
        $this->assertSame('COMMIT', $caught->getSqlStatement());
        // The driver's error number, whichever one the server sends for a killed connection.
        $this->assertGreaterThan(0, $caught->getCode());
        $this->assertFalse(QueryUtils::isInTransaction());
    }

    public function testInOuterTransactionThrowsWhenTheConnectionIsLostBeforeItCommits(): void
    {
        $caught = null;
        try {
            QueryUtils::inOuterTransaction(function (): void {
                QueryUtils::inTransaction(function (): void {
                    $this->insert('lost');
                });
                $this->killDoomedConnection();
            });
        } catch (\RuntimeException $e) {
            $caught = $e;
        }

        $this->assertInstanceOf(\RuntimeException::class, $caught);
        $this->assertFalse(QueryUtils::isInTransaction());
    }

    public function testInTransactionCommitsOnAConnectionThatStaysUp(): void
    {
        QueryUtils::inTransaction(function (): void {
            $this->insert('kept');
        });

        $this->assertFalse(QueryUtils::isInTransaction());
        $rows = QueryUtils::fetchRecordsNoLog('SELECT `value` FROM `' . self::TABLE . '`', []);
        $this->assertSame([['value' => 'kept']], $rows);
    }

    private function insert(string $value): void
    {
        QueryUtils::sqlStatementThrowException('INSERT INTO `' . self::TABLE . '` (`value`) VALUES (?)', [$value], true);
    }

    /**
     * Kills the doomed connection from the application connection, the way a
     * server restart or a network drop would end it.
     */
    private function killDoomedConnection(): void
    {
        // MySQL can't prepare KILL, so the id goes into the statement; it is an int.
        $threadId = $this->doomed->_connectionID->thread_id;
        $this->assertNotFalse($this->application->ExecuteNoLog('KILL CONNECTION ' . $threadId));
    }
}
