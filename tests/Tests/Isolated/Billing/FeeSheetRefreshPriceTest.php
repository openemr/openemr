<?php

/**
 * Verify service pricing during Fee Sheet refresh.
 *
 * @package OpenEMR
 * @link https://www.open-emr.org
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing;

use OpenEMR\Billing\FeeSheetRefreshPrice;
use PHPUnit\Framework\TestCase;

final class FeeSheetRefreshPriceTest extends TestCase
{
    public function testMissingDiagnosisFieldsDefaultToOneUnitAndZeroFee(): void
    {
        self::assertSame([1, 0.0], FeeSheetRefreshPrice::calculate([], ['diag' => 1, 'fee' => 0], self::unexpectedLookup(...)));
    }

    public function testEnteredPriceRetainsSignedUnitsAndDefaultsZeroUnits(): void
    {
        self::assertSame([-2, -7.5], FeeSheetRefreshPrice::calculate(['price' => ' 3.75 ', 'units' => '-2'], [], self::unexpectedLookup(...)));
        self::assertSame([1, 3.75], FeeSheetRefreshPrice::calculate(['price' => '3.75', 'units' => '0'], [], self::unexpectedLookup(...)));
    }

    public function testLookupUsesThePostedLevelTypeAndCode(): void
    {
        $lookup = static function (string $level, string $type, string $code): string {
            self::assertSame(['standard', 'CPT4', '12345'], [$level, $type, $code]);
            return '4.25';
        };
        $line = ['price' => 'X', 'units' => '2', 'pricelevel' => 'standard', 'code_type' => 'CPT4', 'code' => '12345'];
        self::assertSame([2, 8.5], FeeSheetRefreshPrice::calculate($line, ['fee' => 1], $lookup));
    }

    public function testLookupUsesThePostedModifier(): void
    {
        $lookup = static fn(string $level, string $type, string $code, string $selector, string $modifier): string
            => $modifier === '26' ? '15.00' : '50.00';
        $line = ['price' => 'X', 'code_type' => 'CPT4', 'code' => '12345', 'mod' => ' 26 '];
        self::assertSame([1, 15.0], FeeSheetRefreshPrice::calculate($line, ['fee' => 1], $lookup));
    }

    public function testInvalidPricesRemainUnpriced(): void
    {
        foreach (['', 'abc', '4abc', null, []] as $price) {
            self::assertSame([1, null], FeeSheetRefreshPrice::calculate(['price' => $price], ['fee' => 1], self::unexpectedLookup(...)));
        }
        self::assertSame([1, 0.0], FeeSheetRefreshPrice::calculate(['price' => '0'], ['fee' => 1], self::unexpectedLookup(...)));
    }

    public function testSaveAcceptsExplicitZeroAndRestrictsTheHiddenLookupSentinel(): void
    {
        foreach (['', ' ', 'abc', '3abc', null, []] as $invalid) {
            self::assertFalse(FeeSheetRefreshPrice::isValidForSave($invalid, false));
        }
        self::assertTrue(FeeSheetRefreshPrice::isValidForSave('0.00', false));
        self::assertTrue(FeeSheetRefreshPrice::isValidForSave('-12.50', false));
        self::assertFalse(FeeSheetRefreshPrice::isValidForSave('X', false));
        self::assertTrue(FeeSheetRefreshPrice::isValidForSave('X', true));
    }

    private static function unexpectedLookup(): never
    {
        self::fail('Unexpected price lookup');
    }
}
