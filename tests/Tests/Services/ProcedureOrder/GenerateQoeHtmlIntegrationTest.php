<?php

/**
 * Integration tests for generate_qoe_html() in interface/orders/qoe.inc.php.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\ProcedureOrder;

use Composer\Pcre\Preg;
use ErrorException;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Renders order-entry questions whose options mix "label:code" entries with
 * entries that have no code. Those entries used to raise
 * "Undefined array key 1" warnings while the HTML stayed the same, so the
 * tests turn warnings into exceptions and also pin the rendered options.
 * A code of "0" must render as "0", not fall back to the label.
 */
class GenerateQoeHtmlIntegrationTest extends TestCase
{
    /** Lab id no real procedure provider uses, so tearDown deletes only these rows. */
    private const int LAB_ID = 987654321;

    private const string PROCEDURE_CODE = 'QOE-TEST';

    private const string QUESTION_CODE = 'Q1';

    /** Order id no real order uses, so tearDown deletes only this test's answers. */
    private const int ORDER_ID = 987654322;

    private int $procedureTypeId = 0;

    public static function setUpBeforeClass(): void
    {
        require_once OEGlobalsBag::getInstance()->getProjectDir() . '/interface/orders/qoe.inc.php';
    }

    protected function setUp(): void
    {
        $this->procedureTypeId = (int) QueryUtils::sqlInsert(
            <<<'SQL'
            INSERT INTO procedure_type
            SET
                name = 'QOE test',
                lab_id = ?,
                procedure_code = ?,
                procedure_type = 'ord'
            SQL,
            [self::LAB_ID, self::PROCEDURE_CODE]
        );
        $this->assertGreaterThan(0, $this->procedureTypeId);
    }

    protected function tearDown(): void
    {
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM procedure_answers WHERE procedure_order_id = ? AND procedure_code = ?',
            [self::ORDER_ID, self::PROCEDURE_CODE]
        );
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM procedure_questions WHERE lab_id = ? AND procedure_code = ?',
            [self::LAB_ID, self::PROCEDURE_CODE]
        );
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM procedure_type WHERE lab_id = ? AND procedure_code = ?',
            [self::LAB_ID, self::PROCEDURE_CODE]
        );
    }

    /**
     * @return array<string, array{string, string, list<array{string, string}>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function optionsProvider(): array
    {
        return [
            'checkboxes' => [
                'M',
                'Alpha:A;Beta',
                [['A', 'Alpha'], ['Beta', 'Beta']],
            ],
            'checkboxes with a code of zero' => [
                'M',
                'No:0;Yes:1;0',
                [['0', 'No'], ['1', 'Yes'], ['0', '0']],
            ],
            'radio buttons with a code of zero' => [
                'S',
                'No:0;Yes:1;0',
                [['0', 'No'], ['1', 'Yes'], ['0', '0']],
            ],
            'drop list with a code of zero' => [
                'S',
                'No:0;a:1;b:2;c:3;d:4;0',
                [['0', 'No'], ['1', 'a'], ['2', 'b'], ['3', 'c'], ['4', 'd'], ['0', '0']],
            ],
            'radio buttons with a trailing separator' => [
                'S',
                'Yes:Y;No:N;',
                [['Y', 'Yes'], ['N', 'No'], ['', 'No Answer']],
            ],
            'drop list' => [
                'S',
                'a:1;b:2;c;d:4;e:5;f:6',
                [['1', 'a'], ['2', 'b'], ['c', 'c'], ['4', 'd'], ['5', 'e'], ['6', 'f']],
            ],
        ];
    }

    /**
     * @param list<array{string, string}> $expected value and label of each rendered option
     */
    #[Test]
    #[DataProvider('optionsProvider')]
    public function testOptionsWithoutCodeRenderWithoutWarnings(string $fldtype, string $options, array $expected): void
    {
        $this->addQuestion($fldtype, $options);

        // phpunit.xml does not fail on warnings, so turn them into exceptions.
        set_error_handler(static function (int $errno, string $errstr, string $errfile, int $errline): never {
            throw new ErrorException($errstr, 0, $errno, $errfile, $errline);
        }, E_WARNING);
        try {
            $html = generate_qoe_html($this->procedureTypeId);
        } finally {
            restore_error_handler();
        }

        Preg::matchAllStrictGroups("/value='([^']*)'[^>]*>([^<]*)</", $html, $matches);
        $rendered = array_map(
            static fn(string $value, string $label): array => [$value, trim($label, ' />')],
            $matches[1],
            $matches[2]
        );
        $this->assertSame($expected, $rendered);
    }

    /**
     * @return array<string, array{string, string, string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function savedChoiceProvider(): array
    {
        return [
            'checkboxes' => ['M', 'Unknown:00;No:0;Yes:1', '0', '0'],
            'radio buttons' => ['S', 'Unknown:00;No:0;Yes:1', '0', '0'],
            'drop list' => ['S', 'Unknown:00;No:0;a:1;b:2;c:3;d:4', '0', '0'],
            'drop list saved with the label' => ['S', 'Unknown:00;No:0;a:1;b:2;c:3;d:4', 'No', '0'],
            'zero label that is another code' => ['S', '2:1;1:0', '1', '1'],
        ];
    }

    #[Test]
    #[DataProvider('savedChoiceProvider')]
    public function reopeningAnOrderSelectsOnlyTheSavedChoice(string $fldtype, string $options, string $saved, string $selected): void
    {
        $this->addQuestion($fldtype, $options);
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            INSERT INTO procedure_answers
            SET
                procedure_order_id = ?,
                procedure_order_seq = 1,
                question_code = ?,
                answer_seq = 1,
                answer = ?,
                procedure_code = ?
            SQL,
            [self::ORDER_ID, self::QUESTION_CODE, $saved, self::PROCEDURE_CODE]
        );

        $html = generate_qoe_html($this->procedureTypeId, self::ORDER_ID, 1);

        Preg::matchAllStrictGroups("/value='([^']*)' (?:checked|selected)/", $html, $matches);
        $this->assertSame([$selected], $matches[1]);
    }

    private function addQuestion(string $fldtype, string $options): void
    {
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            INSERT INTO procedure_questions
            SET
                lab_id = ?,
                procedure_code = ?,
                question_code = ?,
                question_text = 'Question',
                fldtype = ?,
                options = ?,
                activity = 1
            SQL,
            [self::LAB_ID, self::PROCEDURE_CODE, self::QUESTION_CODE, $fldtype, $options]
        );
    }
}
