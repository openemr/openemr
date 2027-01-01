<?php

/**
 * saveProcedureOrderCodes() replaces an order's order-entry answers in one transaction.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Yezheng Li <16505983+yezhengli-Mr9@users.noreply.github.com>
 * @copyright Copyright (c) 2026 Yezheng Li <16505983+yezhengli-Mr9@users.noreply.github.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\ProcedureOrder;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use OpenEMR\BC\DatabaseConnectionOptions;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\ProcedureOrder\ProcedureOrderAnswerReplacement;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The save deletes the order's answers and writes them again. A failure after the delete must leave the earlier
 * answers in place. The test uses its own lab id, order id and procedure code, and removes every row carrying them.
 */
class SaveProcedureOrderCodesTransactionTest extends TestCase
{
    /** Marks every row this test writes. */
    private const string PROCEDURE_CODE = 'TEST-QOE-TXN';

    /** A lab id and order id no real data uses. */
    private const int LAB_ID = 987654322;

    private const int ORDER_ID = 987654322;

    /** The server's error number for a statement that gave up waiting for a lock. */
    private const int LOCK_WAIT_TIMEOUT = 1205;

    private int $procedureTypeId = 0;

    public static function setUpBeforeClass(): void
    {
        require_once OEGlobalsBag::getInstance()->getProjectDir() . '/interface/forms/procedure_order/procedure_order_save_functions.php';
    }

    protected function setUp(): void
    {
        $this->removeRows();
        // common.php creates the order row before it saves the order's lines.
        $this->insertOrderRow(self::ORDER_ID);
        $this->procedureTypeId = (int) QueryUtils::sqlInsert(
            "INSERT INTO procedure_type SET name = ?, lab_id = ?, procedure_code = ?, procedure_type = 'ord', description = ?",
            ['Answers transaction', self::LAB_ID, self::PROCEDURE_CODE, self::PROCEDURE_CODE]
        );
        // A free-text question, then a gestational age (fldtype G) question saved after it.
        foreach ([['FAST', 1, 'T'], ['GEST', 2, 'G']] as [$code, $seq, $fldtype]) {
            QueryUtils::sqlStatementThrowException(
                "INSERT INTO procedure_questions SET lab_id = ?, procedure_code = ?, question_code = ?, seq = ?, "
                . "question_text = ?, required = 0, maxsize = 0, fldtype = ?, options = '', tips = '', activity = 1",
                [self::LAB_ID, self::PROCEDURE_CODE, $code, $seq, $code, $fldtype]
            );
        }
        saveProcedureOrderCodes(self::ORDER_ID, $this->post('12 hours', '20'));
    }

    protected function tearDown(): void
    {
        $this->removeRows();
    }

    #[Test]
    public function aSaveReplacesTheAnswers(): void
    {
        $this->assertSame(['FAST=12 hours', 'GEST=143'], $this->savedAnswers());

        saveProcedureOrderCodes(self::ORDER_ID, $this->post('8 hours', '21'));

        $this->assertSame(['FAST=8 hours', 'GEST=150'], $this->savedAnswers());
    }

    #[Test]
    public function aFailedSaveKeepsTheEarlierAnswers(): void
    {
        $this->expectException(\TypeError::class);
        try {
            // The first answer is rewritten, then the non-numeric weeks make the gestational age answer throw.
            saveProcedureOrderCodes(self::ORDER_ID, $this->post('8 hours', 'twenty'));
        } finally {
            $this->assertSame(['FAST=12 hours', 'GEST=143'], $this->savedAnswers());
            $this->assertFalse(QueryUtils::isInTransaction(), 'The failed save must not leave a transaction open');
        }
    }

    #[Test]
    public function aDatabaseFailureRollsBackBeforeReturning(): void
    {
        $failedStatement = null;
        $this->withSecondConnection(function (Connection $other) use (&$failedStatement): void {
            // The save deletes the answers, then times out updating the order line that this connection holds.
            $other->fetchOne(
                'SELECT procedure_order_seq FROM procedure_order_code WHERE procedure_order_id = ? FOR UPDATE',
                [self::ORDER_ID]
            );
            $this->withShortLockWait(function () use (&$failedStatement): void {
                try {
                    saveProcedureOrderCodes(self::ORDER_ID, $this->post('8 hours', '21'));
                } catch (SqlQueryException $e) {
                    $failedStatement = $e->getSqlStatement();
                }
            });
            $this->assertSame(['FAST=12 hours', 'GEST=143'], $this->savedAnswers());
            $this->assertFalse(QueryUtils::isInTransaction(), 'Rollback must finish before returning to the caller');
        });

        $this->assertIsString($failedStatement, 'The save must fail');
        $this->assertStringStartsWith('UPDATE procedure_order_code', $failedStatement);
    }

    #[Test]
    public function aNewOrderDoesNotLockTheGapForAnotherOrdersAnswers(): void
    {
        $this->assertNeighborInsertSucceeds(static function (int $orderId, Connection $other): void {
            self::assertSame(1, $other->insert('procedure_answers', [
                'procedure_order_id' => $orderId + 1,
                'procedure_order_seq' => 1,
                'question_code' => 'FAST',
                'answer_seq' => 1,
                'answer' => '8 hours',
            ]));
        });
    }

    #[Test]
    public function aLineWithoutSpecimensDoesNotLockTheGapForAnotherOrdersSpecimen(): void
    {
        $this->assertNeighborInsertSucceeds(static function (int $orderId, Connection $other): void {
            saveProcedureSpecimens($orderId, 1, [], 0);

            self::assertSame(1, $other->insert('procedure_specimen', [
                'procedure_order_id' => $orderId + 1,
                'procedure_order_seq' => 2,
                'specimen_identifier' => 'neighbor specimen',
            ]));
        });
    }

    #[Test]
    public function removingAnExistingSpecimenStillDeletesIt(): void
    {
        $post = $this->post('8 hours', '21');
        $post['form_proc_specimen_identifier'] = [['existing specimen']];
        saveProcedureOrderCodes(self::ORDER_ID, $post);
        $this->assertSame(['existing specimen'], $this->savedSpecimenIdentifiers());

        saveProcedureOrderCodes(self::ORDER_ID, $this->post('8 hours', '21'));
        $this->assertSame([], $this->savedSpecimenIdentifiers());
    }

    #[Test]
    public function aSecondSaveOfTheSameOrderWaitsForTheFirst(): void
    {
        $secondSaveWaited = false;
        $this->withSecondConnection(static function (Connection $other) use (&$secondSaveWaited): void {
            (new ProcedureOrderAnswerReplacement())->save(
                self::ORDER_ID,
                static function () use ($other, &$secondSaveWaited): array {
                    try {
                        $other->fetchOne(
                            'SELECT procedure_order_id FROM procedure_order WHERE procedure_order_id = ? FOR UPDATE',
                            [self::ORDER_ID]
                        );
                    } catch (LockWaitTimeoutException) {
                        $secondSaveWaited = true;
                    }
                    return [];
                }
            );
        });

        $this->assertTrue($secondSaveWaited, 'A second save must wait until the first save of the order commits');
    }

    /**
     * The first plain read in a transaction fixes what its later plain reads see. If save() read anything before it
     * locked the order row, it would go on to work from the order as it was before the other save committed.
     */
    #[Test]
    public function aSaveReadsNothingBeforeItHoldsTheOrderLock(): void
    {
        $rollbackOnTimeout = QueryUtils::fetchSingleValue('SELECT @@GLOBAL.innodb_rollback_on_timeout AS setting', 'setting');
        self::assertIsNumeric($rollbackOnTimeout);
        self::assertSame(0, (int) $rollbackOnTimeout, 'A timeout that ends the transaction would hide an early read');

        $specimensSeen = [];
        $saveError = null;
        $this->withSecondConnection(function (Connection $other) use (&$specimensSeen, &$saveError): void {
            // The other save holds the order row and has not committed its new specimen.
            $other->fetchOne(
                'SELECT procedure_order_id FROM procedure_order WHERE procedure_order_id = ? FOR UPDATE',
                [self::ORDER_ID]
            );
            $other->insert('procedure_specimen', [
                'procedure_order_id' => self::ORDER_ID,
                'procedure_order_seq' => 1,
                'specimen_identifier' => 'other save',
            ]);

            $this->withShortLockWait(function () use ($other, &$specimensSeen, &$saveError): void {
                try {
                    // The save joins this transaction. A lock timeout undoes only the statement that waited, so the
                    // transaction stays open and keeps the view of anything the save read before it.
                    QueryUtils::inOuterTransaction(function () use ($other, &$specimensSeen, &$saveError): void {
                        try {
                            (new ProcedureOrderAnswerReplacement())->save(self::ORDER_ID, static fn(): array => []);
                        } catch (SqlQueryException) {
                            $saveError = OEGlobalsBag::getInstance()->getInt('last_mysql_error_no');
                        }
                        $other->commit();
                        $other->beginTransaction();
                        $specimensSeen = $this->savedSpecimenIdentifiers();
                    });
                } catch (\RuntimeException) {
                    // The failed save makes the outer transaction roll back and throw.
                }
            });
        });

        $this->assertSame(self::LOCK_WAIT_TIMEOUT, $saveError, 'The save must wait for the order row');
        $this->assertSame(['other save'], $specimensSeen);
    }

    /** @param Closure(int, Connection): void $insertNeighbor */
    private function assertNeighborInsertSucceeds(Closure $insertNeighbor): void
    {
        $maxOrderId = QueryUtils::fetchSingleValue(
            <<<'SQL'
            SELECT GREATEST(
                (SELECT COALESCE(MAX(procedure_order_id), 0) FROM procedure_order),
                (SELECT COALESCE(MAX(procedure_order_id), 0) FROM procedure_answers),
                (SELECT COALESCE(MAX(procedure_order_id), 0) FROM procedure_specimen)
            ) AS order_id
            SQL,
            'order_id'
        );
        self::assertIsNumeric($maxOrderId);
        $orderId = (int) $maxOrderId + 1;
        $this->insertOrderRow($orderId);
        try {
            $this->withSecondConnection(static function (Connection $other) use ($insertNeighbor, $orderId): void {
                (new ProcedureOrderAnswerReplacement())->save(
                    $orderId,
                    static function () use ($insertNeighbor, $orderId, $other): array {
                        $insertNeighbor($orderId, $other);
                        return [];
                    }
                );
            });
        } finally {
            QueryUtils::sqlStatementThrowException('DELETE FROM procedure_order WHERE procedure_order_id = ?', [$orderId]);
        }
    }

    /**
     * Runs $test during a REPEATABLE READ save, with a second connection that gives up on a lock after one second.
     * The second connection's writes are rolled back.
     *
     * @param Closure(Connection): void $test
     */
    private function withSecondConnection(Closure $test): void
    {
        $other = DriverManager::getConnection(
            DatabaseConnectionOptions::forSite(OEGlobalsBag::getInstance()->getString('OE_SITE_DIR'))->toDbalParams()
        );
        try {
            $other->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
            $other->beginTransaction();
            try {
                QueryUtils::sqlStatementThrowException('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                $test($other);
            } finally {
                $other->rollBack();
            }
        } finally {
            $other->close();
        }
    }

    /**
     * Runs $test while the application's own connection gives up on a lock after one second.
     *
     * @param Closure(): void $test
     */
    private function withShortLockWait(Closure $test): void
    {
        $sessionTimeout = QueryUtils::fetchSingleValue('SELECT @@SESSION.innodb_lock_wait_timeout AS seconds', 'seconds');
        self::assertIsNumeric($sessionTimeout);
        QueryUtils::sqlStatementThrowException('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            $test();
        } finally {
            QueryUtils::sqlStatementThrowException('SET SESSION innodb_lock_wait_timeout = ' . (int) $sessionTimeout);
        }
    }

    private function insertOrderRow(int $orderId): void
    {
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO procedure_order SET procedure_order_id = ?, patient_id = 0',
            [$orderId]
        );
    }

    /** @return list<mixed> */
    private function savedSpecimenIdentifiers(): array
    {
        return QueryUtils::fetchTableColumn(
            'SELECT specimen_identifier FROM procedure_specimen WHERE procedure_order_id = ?',
            'specimen_identifier',
            [self::ORDER_ID]
        );
    }

    /**
     * What the order form posts for one order line with both questions answered.
     *
     * @return array<string, mixed>
     */
    private function post(string $fasting, string $weeks): array
    {
        return [
            'form_proc_type' => [$this->procedureTypeId],
            'form_proc_order_seq' => [1],
            'form_proc_type_diag' => [''],
            'form_proc_order_title' => ['Answers transaction'],
            'form_transport' => [''],
            'form_procedure_type' => ['laboratory_test'],
            'ans0_FAST' => $fasting,
            'G1_ans0_GEST' => $weeks,
            'G2_ans0_GEST' => '3',
        ];
    }

    /** @return list<string> */
    private function savedAnswers(): array
    {
        $rows = QueryUtils::fetchRecords(
            'SELECT question_code, answer FROM procedure_answers WHERE procedure_order_id = ? ORDER BY question_code, answer_seq',
            [self::ORDER_ID]
        );
        $answers = [];
        foreach ($rows as $row) {
            $answers[] = (is_string($row['question_code'] ?? null) ? $row['question_code'] : '')
                . '=' . (is_string($row['answer'] ?? null) ? $row['answer'] : '');
        }
        return $answers;
    }

    private function removeRows(): void
    {
        foreach (['procedure_answers', 'procedure_specimen', 'procedure_order_code'] as $table) {
            QueryUtils::sqlStatementThrowException("DELETE FROM $table WHERE procedure_order_id = ?", [self::ORDER_ID]);
        }
        QueryUtils::sqlStatementThrowException('DELETE FROM procedure_order WHERE procedure_order_id = ?', [self::ORDER_ID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM procedure_questions WHERE procedure_code = ?', [self::PROCEDURE_CODE]);
        QueryUtils::sqlStatementThrowException('DELETE FROM procedure_type WHERE procedure_code = ?', [self::PROCEDURE_CODE]);
    }
}
