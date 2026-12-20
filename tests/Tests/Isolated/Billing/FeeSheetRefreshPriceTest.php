<?php

/**
 * @package OpenEMR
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

    private static function unexpectedLookup(): never
    {
        self::fail('Unexpected price lookup');
    }
}
