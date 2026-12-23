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
}
