<?php

/**
 * Isolated tests for the price a saved fee sheet line keeps when the user can't see prices.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing;

use OpenEMR\Billing\FeeSheetSavedPrice;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FeeSheetSavedPriceTest extends TestCase
{
    #[DataProvider('levels')]
    public function testOnlyAnotherLevelPricesTheLineAgain(string $saved, string $posted, string $default, ?float $expected): void
    {
        $price = new FeeSheetSavedPrice(130.0, 2.0, $saved);

        self::assertSame($expected, $price->unitPrice($posted, $default));
    }

    /**
     * @return array<string, array{string, string, string, ?float}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function levels(): array
    {
        return [
            'none posted' => ['standard', '', 'standard', 65.0],
            'the saved level' => ['second', 'second', 'standard', 65.0],
            'the default, which the page chose' => ['', 'standard', 'standard', 65.0],
            'the default, chosen in place of the saved level' => ['second', 'standard', 'standard', null],
            'another level' => ['standard', 'second', 'standard', null],
            'another level, none saved' => ['', 'second', 'standard', null],
            'any level, none saved and no default' => ['', 'second', '', null],
        ];
    }

    public function testReadsABillingRow(): void
    {
        $row = ['fee' => '130.00', 'units' => 2, 'pricelevel' => null];

        self::assertSame(65.0, FeeSheetSavedPrice::fromRow($row, 'units')->unitPrice('', 'standard'));
    }

    public function testAProductIsPricedByTheUnitsOnThePage(): void
    {
        $row = ['fee' => '50.00', 'quantity' => 20, 'pricelevel' => 'standard'];

        self::assertSame(25.0, FeeSheetSavedPrice::fromRow($row, 'quantity', 10.0)->unitPrice('standard', 'standard'));
    }

    public function testARowWithNoUnitsIsOneUnit(): void
    {
        self::assertSame(65.0, FeeSheetSavedPrice::fromRow(['fee' => '65.00', 'units' => null], 'units')->unitPrice('', ''));
    }

    public function testARowWithNoFeeIsFree(): void
    {
        self::assertSame(0.0, FeeSheetSavedPrice::fromRow([], 'units')->unitPrice('', ''));
    }
}
