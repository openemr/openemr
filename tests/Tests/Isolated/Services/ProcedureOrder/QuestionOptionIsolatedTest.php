<?php

/**
 * Isolated tests for parsing one choice of an order-entry question.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\ProcedureOrder;

use OpenEMR\Services\ProcedureOrder\QuestionOption;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class QuestionOptionIsolatedTest extends TestCase
{
    /**
     * @return array<string, array{string, string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function choices(): array
    {
        return [
            'label and code' => ['Yes:Y', 'Yes', 'Y'],
            'code of zero' => ['No:0', 'No', '0'],
            'bare zero' => ['0', '0', '0'],
            'no code' => ['Beta', 'Beta', 'Beta'],
            'empty code' => ['Beta:', 'Beta', 'Beta'],
            'empty choice' => ['', '', ''],
            'text after a second colon' => ['a:b:c', 'a', 'b'],
            'spaces around the code' => ['Two: 2 ', 'Two', '2'],
            'blank code' => ['Beta: ', 'Beta', 'Beta'],
            'blank choice' => [' : ', ' ', ''],
        ];
    }

    #[Test]
    #[DataProvider('choices')]
    public function parsesLabelAndCode(string $choice, string $label, string $code): void
    {
        $option = QuestionOption::fromChoice($choice);

        $this->assertSame($label, $option->label);
        $this->assertSame($code, $option->code);
    }

    /**
     * @return array<string, array{string, list<string>, list<string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function savedAnswers(): array
    {
        return [
            'nothing saved' => ['No:0;Yes:1', [], []],
            'saved codes' => ['No:0;Yes:1', ['0', '1'], ['0', '1']],
            'label saved for a code of zero' => ['No:0;Yes:1', ['No'], ['0']],
            'label that is also the code of another choice' => ['2:1;1:0', ['1'], ['1']],
            'label of a nonzero code' => ['No:0;Yes:1', ['Yes'], ['Yes']],
            'label of a code that only equals zero numerically' => ['Unknown:00', ['Unknown'], ['Unknown']],
        ];
    }

    /**
     * @param list<string> $saved
     * @param list<string> $expected
     */
    #[Test]
    #[DataProvider('savedAnswers')]
    public function turnsSavedAnswersIntoCodes(string $options, array $saved, array $expected): void
    {
        $this->assertSame($expected, QuestionOption::answerCodes(explode(';', $options), $saved));
    }
}
