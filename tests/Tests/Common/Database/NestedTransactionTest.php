<?php

/**
 * Database tests for transactions started inside other transactions: an inner
 * level commits with the outer transaction, rolling it back undoes only its
 * own work, and a transaction the server ended under an inner level is not
 * committed in part.
 *
 * @see https://github.com/openemr/openemr/issues/15656
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Common\Database;

use ADODB_mysqli_log;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use OpenEMR\BC\DatabaseConnectionOptions;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\TestCase;

final class NestedTransactionTest extends TestCase
{
    // A real table, not a temporary one, so the second connection can see
    // what has been committed.
    private const TABLE = 'nested_transaction_test';

    private Connection $other;

    public static function setUpBeforeClass(): void
    {
        QueryUtils::sqlStatementThrowException(
            'CREATE TABLE IF NOT EXISTS `' . self::TABLE . '` (`value` VARCHAR(20) NOT NULL) ENGINE=InnoDB',
            [],
            true,
        );
    }

    public static function tearDownAfterClass(): void
    {
        QueryUtils::sqlStatementThrowException('DROP TABLE IF EXISTS `' . self::TABLE . '`', [], true);
    }

    protected function setUp(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM `' . self::TABLE . '`', [], true);
        $this->other = DriverManager::getConnection(
            DatabaseConnectionOptions::forSite(OEGlobalsBag::getInstance()->getString('OE_SITE_DIR'))->toDbalParams()
        );
    }

    protected function tearDown(): void
    {
        $this->other->close();
        // A failed test must not leave a level open for the next one.
        self::database()->rollbackOpenTransaction();
    }

    public function testAnInnerTransactionCommitsWithTheOuterOne(): void
    {
        $seenInside = QueryUtils::inTransaction(function (): array {
            $this->insert('outer');
            QueryUtils::inTransaction(function (): void {
                $this->insert('inner');
            });
            return $this->committed();
        });

        $this->assertSame([], $seenInside, 'nothing is committed before the outer transaction ends');
        $this->assertSame(['outer', 'inner'], $this->committed());
    }

    public function testRollingBackTheOuterTransactionUndoesAnInnerOneThatCommitted(): void
    {
        $caught = null;
        try {
            QueryUtils::inTransaction(function (): never {
                $this->insert('outer');
                QueryUtils::inTransaction(function (): void {
                    $this->insert('inner');
                });
                throw new \RuntimeException('outer failed');
            });
        } catch (\RuntimeException $e) {
            $caught = $e;
        }

        $this->assertSame('outer failed', $caught->getMessage());
        $this->assertSame([], $this->committed());
    }

    public function testRollingBackAnInnerTransactionUndoesOnlyItsOwnWork(): void
    {
        QueryUtils::inTransaction(function (): void {
            $this->insert('before');
            try {
                QueryUtils::inTransaction(function (): never {
                    $this->insert('inner');
                    throw new \RuntimeException('inner failed');
                });
            } catch (\RuntimeException) {
                // The caller carries on without the inner work.
            }
            $this->insert('after');
        });

        $this->assertSame(['before', 'after'], $this->committed());
    }

    public function testLevelsNestMoreThanOneDeep(): void
    {
        QueryUtils::inTransaction(function (): void {
            $this->insert('first');
            QueryUtils::inTransaction(function (): void {
                $this->insert('second');
                try {
                    QueryUtils::inTransaction(function (): never {
                        $this->insert('third');
                        throw new \RuntimeException('third failed');
                    });
                } catch (\RuntimeException) {
                }
            });
        });

        $this->assertSame(['first', 'second'], $this->committed());
    }

    public function testCommittingAnInnerLevelWithFailureRollsBackOnlyThatLevel(): void
    {
        $database = self::database();
        QueryUtils::inTransaction(function () use ($database): void {
            $this->insert('outer');
            // @phpstan-ignore openemr.transactionControl (testing a level started directly)
            $database->BeginTrans();
            $this->insert('inner');
            // @phpstan-ignore openemr.transactionControl (testing a level committed directly)
            $database->CommitTrans(false);
            $this->assertSame(1, $database->transactionDepth());
        });

        $this->assertSame(['outer'], $this->committed());
    }

    public function testASmartTransactionInsideATransactionIsALevelOfIt(): void
    {
        $database = self::database();
        QueryUtils::inTransaction(function () use ($database): void {
            $this->insert('outer');
            // @phpstan-ignore openemr.transactionControl (testing a smart transaction)
            $database->StartTrans();
            $this->insert('smart');
            // @phpstan-ignore openemr.transactionControl (testing a smart transaction)
            $database->FailTrans();
            // @phpstan-ignore openemr.transactionControl (testing a smart transaction)
            $database->CompleteTrans();
        });

        $this->assertSame(['outer'], $this->committed());
    }

    public function testATransactionTheServerRolledBackUnderAnInnerLevelIsNotCommitted(): void
    {
        $caught = null;
        try {
            QueryUtils::inTransaction(function (): void {
                $this->insert('before');
                try {
                    QueryUtils::inTransaction(function (): never {
                        $this->insert('inner');
                        // What a deadlock does: the server rolls back the
                        // whole transaction, savepoints included.
                        // @phpstan-ignore openemr.transactionControl (simulating a deadlock's rollback)
                        QueryUtils::sqlStatementThrowException('ROLLBACK', [], true);
                        throw new \RuntimeException('Deadlock found when trying to get lock');
                    });
                } catch (\RuntimeException) {
                    // A caller that carries on after the inner failure.
                }
                $this->insert('after');
            });
        } catch (\RuntimeException $e) {
            $caught = $e;
        }

        $this->assertInstanceOf(\RuntimeException::class, $caught);
        $this->assertSame(
            'The database transaction ended before it was committed, so its work was rolled back',
            $caught->getMessage()
        );
        $this->assertSame([], $this->committed(), 'no part of the transaction is committed');
        $this->assertSame(0, self::database()->transactionDepth());
    }

    public function testATransactionCommittedImplicitlyUnderAnInnerLevelFailsTheOuterCommit(): void
    {
        $caught = null;
        try {
            QueryUtils::inTransaction(function (): void {
                $this->insert('before');
                QueryUtils::inTransaction(function (): void {
                    // What a statement that commits implicitly (DDL) does.
                    // @phpstan-ignore openemr.transactionControl (simulating an implicit commit)
                    QueryUtils::sqlStatementThrowException('COMMIT', [], true);
                });
                $this->insert('after');
            });
        } catch (\RuntimeException $e) {
            $caught = $e;
        }

        $this->assertNotNull($caught, 'the outer commit reports that the transaction did not hold');
        $this->assertSame(['before'], $this->committed(), 'what ran after the implicit commit is rolled back');
    }

    public function testRollingBackWithNoTransactionOpenChangesNothing(): void
    {
        // @phpstan-ignore openemr.transactionControl (testing a rollback with no transaction open)
        QueryUtils::rollbackTransaction();
        QueryUtils::inTransaction(function (): void {
            $this->insert('value');
        });

        $this->assertSame(['value'], $this->committed());
        $this->assertSame(0, self::database()->transactionDepth());
    }

    public function testAnOpenTransactionIsRolledBackAtTheEndOfTheRequest(): void
    {
        // @phpstan-ignore openemr.transactionControl (testing a transaction left open)
        QueryUtils::startTransaction();
        $this->insert('outer');
        // @phpstan-ignore openemr.transactionControl (testing a transaction left open)
        QueryUtils::startTransaction();
        $this->insert('inner');

        $this->assertTrue(self::database()->rollbackOpenTransaction());
        $this->assertFalse(self::database()->rollbackOpenTransaction(), 'nothing is left open');
        $this->assertSame([], $this->committed());
        $this->assertSame(0, self::database()->transactionDepth());
    }

    public function testAnOpenSmartTransactionIsRolledBackAtTheEndOfTheRequest(): void
    {
        $database = self::database();
        $errorHandler = $database->raiseErrorFn;
        // @phpstan-ignore openemr.transactionControl (testing a smart transaction)
        $database->StartTrans();
        $this->insert('smart');
        QueryUtils::inTransaction(function (): void {
            $this->insert('inside');
        });

        $this->assertTrue($database->rollbackOpenTransaction());
        $this->assertSame([], $this->committed());
        $this->assertSame(0, $database->transactionDepth());
        $this->assertSame($errorHandler, $database->raiseErrorFn, 'the error handler from before is back');
        QueryUtils::inTransaction(function (): void {
            $this->insert('after');
        });
        $this->assertSame(['after'], $this->committed(), 'the connection works normally afterwards');
    }

    public function testASmartTransactionAfterTheEndOfRequestRollbackHandlesAnError(): void
    {
        $database = self::database();
        // @phpstan-ignore openemr.transactionControl (testing a smart transaction)
        $database->StartTrans();
        $this->assertTrue($database->rollbackOpenTransaction());

        // Left in place, the old smart transaction's error monitor would be
        // saved as the handler to restore here and call itself on the error.
        // @phpstan-ignore openemr.transactionControl (testing a smart transaction)
        $database->StartTrans();
        $this->assertFalse($database->ExecuteNoLog('SELECT * FROM `no_such_table_for_this_test`'));
        // @phpstan-ignore openemr.transactionControl (testing a smart transaction)
        $this->assertFalse($database->CompleteTrans(), 'the error rolls the smart transaction back');
        $this->assertSame(0, $database->transactionDepth());
    }

    private static function database(): ADODB_mysqli_log
    {
        $adodb = OEGlobalsBag::getInstance()->get('adodb');
        $database = is_array($adodb) ? ($adodb['db'] ?? null) : null;
        self::assertInstanceOf(ADODB_mysqli_log::class, $database);
        return $database;
    }

    private function insert(string $value): void
    {
        QueryUtils::sqlInsert('INSERT INTO `' . self::TABLE . '` (`value`) VALUES (?)', [$value]);
    }

    /**
     * What another connection sees: the committed rows.
     *
     * @return list<string>
     */
    private function committed(): array
    {
        $values = [];
        foreach ($this->other->fetchFirstColumn('SELECT `value` FROM `' . self::TABLE . '`') as $value) {
            $this->assertIsString($value);
            $values[] = $value;
        }
        return $values;
    }
}
