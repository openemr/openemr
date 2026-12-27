<?php

/**
 * A gestational age answer may be posted with weeks and no days.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\ProcedureOrder;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class GestationalAgeAnswerTest extends TestCase
{
    /** Marks every row this test writes. */
    private const string PROCEDURE_CODE = 'TEST-QOE-GEST';

    /** A lab id and order id no real data uses. */
    private const int LAB_ID = 987654323;

    private const int ORDER_ID = 987654323;

    private int $procedureTypeId = 0;

    public static function setUpBeforeClass(): void
    {
        require_once OEGlobalsBag::getInstance()->getProjectDir() . '/interface/forms/procedure_order/procedure_order_save_functions.php';
    }

    protected function setUp(): void
    {
        $this->removeRows();
        $this->procedureTypeId = QueryUtils::sqlInsert(
            "INSERT INTO procedure_type SET name = 'Gestational age', lab_id = ?, procedure_code = ?, procedure_type = 'ord'",
            [self::LAB_ID, self::PROCEDURE_CODE]
        );
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO procedure_questions SET lab_id = ?, procedure_code = ?, question_code = 'GEST', seq = 1, "
            . "question_text = 'Gestational age', fldtype = 'G', options = '', tips = '', activity = 1",
            [self::LAB_ID, self::PROCEDURE_CODE]
        );
    }

    protected function tearDown(): void
    {
        $this->removeRows();
    }

    /** @param list<string> $expected */
    #[Test]
    #[TestWith(['20', '3', ['143']], 'weeks and days')]
    #[TestWith(['20', '0', ['140']], 'weeks and zero days')]
    #[TestWith(['20', '', ['140']], 'weeks with days left blank')]
    #[TestWith(['', '', []], 'both left blank')]
    public function theAnswerIsStoredInDays(string $weeks, string $days, array $expected): void
    {
        saveProcedureAnswers(self::ORDER_ID, 1, $this->procedureTypeId, ['G1_ans0_GEST' => $weeks, 'G2_ans0_GEST' => $days], 0);

        $this->assertSame(
            $expected,
            QueryUtils::fetchTableColumn('SELECT answer FROM procedure_answers WHERE procedure_order_id = ?', 'answer', [self::ORDER_ID])
        );
    }

    private function removeRows(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM procedure_answers WHERE procedure_order_id = ?', [self::ORDER_ID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM procedure_questions WHERE procedure_code = ?', [self::PROCEDURE_CODE]);
        QueryUtils::sqlStatementThrowException('DELETE FROM procedure_type WHERE procedure_code = ?', [self::PROCEDURE_CODE]);
    }
}
