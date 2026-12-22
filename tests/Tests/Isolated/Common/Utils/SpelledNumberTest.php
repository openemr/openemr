<?php

/**
 * Tests for SpelledNumber.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Utils;

use OpenEMR\Common\Utils\SpelledNumber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SpelledNumberTest extends TestCase
{
    #[DataProvider('quantityProvider')]
    public function testSpellOut(int|string $quantity, string $expected): void
    {
        self::assertSame($expected, SpelledNumber::spellOut($quantity));
    }

    /**
     * @return array<string, array{int|string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function quantityProvider(): array
    {
        return [
            'int zero' => [0, 'ZERO'],
            'int' => [30, 'THIRTY'],
            'string' => ['30', 'THIRTY'],
            'thousands separator' => ['1,000', 'ONE THOUSAND'],
            'surrounding space' => [' 2,500 ', 'TWO THOUSAND FIVE HUNDRED'],
            'all zeros' => ['00', 'ZERO'],
            'decimal' => ['2.5', 'TWO POINT FIVE'],
            'plus sign' => ['+5', 'FIVE'],
            'double plus sign' => ['++5', ''],
            'trailing decimal point' => ['5.', 'FIVE'],
            'no whole digit' => ['.5', 'ZERO POINT FIVE'],
            'plus sign and no whole digit' => ['+.5', 'ZERO POINT FIVE'],
            'plus sign alone' => ['+', ''],
            'decimal point alone' => ['.', ''],
            'trailing decimal zero' => ['2.50', 'TWO POINT FIVE ZERO'],
            'leading zero decimal' => ['0.5', 'ZERO POINT FIVE'],
            'above float precision' => [
                '9007199254740993',
                'NINE QUADRILLION SEVEN TRILLION ONE HUNDRED NINETY-NINE BILLION TWO HUNDRED FIFTY-FOUR MILLION SEVEN HUNDRED FORTY THOUSAND NINE HUNDRED NINETY-THREE',
            ],
            'leading zero above float precision' => [
                '09007199254740993',
                'NINE QUADRILLION SEVEN TRILLION ONE HUNDRED NINETY-NINE BILLION TWO HUNDRED FIFTY-FOUR MILLION SEVEN HUNDRED FORTY THOUSAND NINE HUNDRED NINETY-THREE',
            ],
            'decimal beyond float precision' => [
                '1.00000000000000001',
                'ONE POINT ZERO ZERO ZERO ZERO ZERO ZERO ZERO ZERO ZERO ZERO ZERO ZERO ZERO ZERO ZERO ZERO ONE',
            ],
            'largest spelled' => [
                '999999999999999999',
                'NINE HUNDRED NINETY-NINE QUADRILLION NINE HUNDRED NINETY-NINE TRILLION NINE HUNDRED NINETY-NINE BILLION NINE HUNDRED NINETY-NINE MILLION NINE HUNDRED NINETY-NINE THOUSAND NINE HUNDRED NINETY-NINE',
            ],
            'too large to spell' => ['1000000000000000000', ''],
            'int too large to spell' => [1000000000000000000, ''],
            'too large to spell with a decimal' => ['1000000000000000000.5', ''],
            'negative int' => [-1, ''],
            'too large for an int' => ['99999999999999999999', ''],
            'negative' => ['-5', ''],
            'misplaced commas' => ['1,0,0', ''],
            'exponent' => ['1e3', ''],
            'not a number' => ['abc', ''],
            'empty' => ['', ''],
        ];
    }
}
