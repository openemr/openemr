<?php

/**
 * Round trip of a multi-select (fldtype M) order-entry question: render it, save a posted array, render again.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\ProcedureOrder;

use Composer\Pcre\Preg;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The order form names each checkbox ans{n}_{code}[] (generate_qoe_html()), saveProcedureAnswers() stores one
 * trimmed procedure_answers row per checked value, and generate_qoe_html() re-checks exactly those boxes. The
 * procedure_questions and procedure_answers tables have no foreign keys, so the test uses its own lab id, order id
 * and procedure code, and removes every row carrying that procedure code.
 */
class MultiSelectQuestionRoundTripTest extends TestCase
{
    /** Marks every row this test writes. */
    private const string PROCEDURE_CODE = 'TEST-QOE-MSEL';

    private const string QUESTION_CODE = 'MSEL';

    /** A lab id and order id no real data uses. */
    private const int LAB_ID = 987654321;

    private const int ORDER_ID = 987654321;

    private const int ORDER_SEQ = 1;

    /** Zero-relative position of the test on the form, the n in the ans{n}_ prefix; generate_qoe_html() takes it as a string. */
    private const string FORM_SEQ = '0';

    /**
     * "01" and "1" must stay distinct; " 2" is a code with a stray space, which the save trims; " : " and the trailing
     * ";" are empty entries, which must not become boxes.
     */
    private const string OPTIONS = 'Zero one:01;One:1;Two: 2; : ;';

    private int $procedureTypeId = 0;

    public static function setUpBeforeClass(): void
    {
        $projectDir = OEGlobalsBag::getInstance()->getProjectDir();
        require_once $projectDir . '/interface/orders/qoe.inc.php';
        require_once $projectDir . '/interface/forms/procedure_order/procedure_order_save_functions.php';
    }

    protected function setUp(): void
    {
        $this->removeRows();
        $this->procedureTypeId = (int) QueryUtils::sqlInsert(
            "INSERT INTO procedure_type SET name = ?, lab_id = ?, procedure_code = ?, procedure_type = 'ord', description = ?",
            ['Multi-select round trip', self::LAB_ID, self::PROCEDURE_CODE, self::PROCEDURE_CODE]
        );
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO procedure_questions SET lab_id = ?, procedure_code = ?, question_code = ?, seq = 1, "
            . "question_text = ?, required = 0, maxsize = 0, fldtype = 'M', options = ?, tips = '', activity = 1",
            [self::LAB_ID, self::PROCEDURE_CODE, self::QUESTION_CODE, 'Pick any', self::OPTIONS]
        );
    }

    protected function tearDown(): void
    {
        $this->removeRows();
    }

    #[Test]
    public function checkboxesPostAsAnArrayNamedForTheQuestion(): void
    {
        $boxes = $this->checkboxes(generate_qoe_html($this->procedureTypeId, 0, 0, self::FORM_SEQ));

        $this->assertSame(['01', '1', '2'], array_column($boxes, 'value'), 'One box per option, posting its trimmed code');
        $this->assertNotContains('', array_column($boxes, 'value'), 'Empty entries draw no box, so no empty answer can be posted');
        $this->assertSame(
            array_fill(0, 3, 'ans0_' . self::QUESTION_CODE . '[]'),
            array_column($boxes, 'name'),
            'Every box posts into one array field for the question'
        );
        $this->assertSame([], $this->checkedValues($boxes), 'Nothing is checked before anything is saved');
    }

    #[Test]
    public function onlyTheSavedBoxesComeBackChecked(): void
    {
        // What the browser posts with "Zero one" and "Two" checked: the field is an array of the boxes' values.
        $post = ['ans0_' . self::QUESTION_CODE => ['01', '2']];
        saveProcedureAnswers(self::ORDER_ID, self::ORDER_SEQ, $this->procedureTypeId, $post, 0);

        $this->assertSame(['01', '2'], $this->savedAnswers(), 'One answer row per checked box');

        $boxes = $this->checkboxes(generate_qoe_html($this->procedureTypeId, self::ORDER_ID, self::ORDER_SEQ, self::FORM_SEQ));
        $this->assertSame(['01', '2'], $this->checkedValues($boxes), '"1" must not match the saved "01"');
    }

    #[Test]
    public function aCodeWithAStraySpaceStillComesBackChecked(): void
    {
        // A posted " 2" (from a form drawn before codes were trimmed) is stored as "2" and re-checks the "Two" box.
        $post = ['ans0_' . self::QUESTION_CODE => [' 2']];
        saveProcedureAnswers(self::ORDER_ID, self::ORDER_SEQ, $this->procedureTypeId, $post, 0);

        $this->assertSame(['2'], $this->savedAnswers());
        $boxes = $this->checkboxes(generate_qoe_html($this->procedureTypeId, self::ORDER_ID, self::ORDER_SEQ, self::FORM_SEQ));
        $this->assertSame(['2'], $this->checkedValues($boxes));
    }

    /**
     * The checkboxes in generated QOE HTML, in order. A list, not keyed by value: PHP would turn the keys "1" and "2"
     * into integers.
     *
     * @return list<array{value: string, name: string, checked: bool}>
     */
    private function checkboxes(string $html): array
    {
        Preg::matchAllStrictGroups("/<input[^>]*type='checkbox'[^>]*>/", $html, $inputs);
        $boxes = [];
        foreach ($inputs[0] as $input) {
            Preg::match("/name='([^']*)'/", $input, $name);
            Preg::match("/value='([^']*)'/", $input, $value);
            $boxes[] = [
                'value' => html_entity_decode($value[1] ?? '', ENT_QUOTES),
                'name' => html_entity_decode($name[1] ?? '', ENT_QUOTES),
                'checked' => str_contains($input, ' checked'),
            ];
        }
        return $boxes;
    }

    /**
     * @param list<array{value: string, name: string, checked: bool}> $boxes
     * @return list<string>
     */
    private function checkedValues(array $boxes): array
    {
        return array_column(array_filter($boxes, static fn(array $box): bool => $box['checked']), 'value');
    }

    /** @return list<string> */
    private function savedAnswers(): array
    {
        $rows = QueryUtils::fetchRecords(
            "SELECT answer FROM procedure_answers WHERE procedure_order_id = ? AND procedure_order_seq = ? AND question_code = ? ORDER BY answer_seq",
            [self::ORDER_ID, self::ORDER_SEQ, self::QUESTION_CODE]
        );
        $answers = [];
        foreach ($rows as $row) {
            $answers[] = is_string($row['answer'] ?? null) ? $row['answer'] : '';
        }
        return $answers;
    }

    private function removeRows(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM procedure_answers WHERE procedure_order_id = ?', [self::ORDER_ID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM procedure_questions WHERE procedure_code = ?', [self::PROCEDURE_CODE]);
        QueryUtils::sqlStatementThrowException('DELETE FROM procedure_type WHERE procedure_code = ?', [self::PROCEDURE_CODE]);
    }
}
