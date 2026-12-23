<?php

/**
 * Which facility names the visit summary shows.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Forms\NewPatient;

use OpenEMR\Forms\NewPatient\VisitSummary;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class VisitSummaryTest extends TestCase
{
    /**
     * @param array<mixed> $row
     * @param array{facility: string|false, billingFacility: string|false} $expected
     */
    #[DataProvider('facilityNameProvider')]
    public function testFacilityNames(array $row, bool $hasAccess, array $expected): void
    {
        $this->assertSame($expected, VisitSummary::facilityNames($row, $hasAccess));
    }

    /**
     * @return array<string, array{array<mixed>, bool, array{facility: string|false, billingFacility: string|false}}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function facilityNameProvider(): array
    {
        return [
            'both facilities' => [
                ['facility_name' => 'Whately Clinic', 'billing_facility_name' => 'Valley Medical Group'],
                true,
                ['facility' => 'Whately Clinic', 'billingFacility' => 'Valley Medical Group'],
            ],
            'service facility row gone' => [
                ['facility_name' => null, 'billing_facility_name' => 'Valley Medical Group'],
                true,
                ['facility' => false, 'billingFacility' => 'Valley Medical Group'],
            ],
            'no billing facility' => [
                ['facility_name' => 'Whately Clinic', 'billing_facility_name' => ''],
                true,
                ['facility' => 'Whately Clinic', 'billingFacility' => false],
            ],
            'columns missing' => [
                [],
                true,
                ['facility' => false, 'billingFacility' => false],
            ],
            'user may not see the visit' => [
                ['facility_name' => 'Whately Clinic', 'billing_facility_name' => 'Valley Medical Group'],
                false,
                ['facility' => false, 'billingFacility' => false],
            ],
        ];
    }

    #[DataProvider('dispensedMedicationsProvider')]
    public function testShowsDispensedMedications(bool $hasAccess, bool $inhousePharmacy, bool $expected): void
    {
        $this->assertSame($expected, VisitSummary::showsDispensedMedications($hasAccess, $inhousePharmacy));
    }

    /**
     * @return array<string, array{bool, bool, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function dispensedMedicationsProvider(): array
    {
        return [
            'pharmacy on, user may see the visit' => [true, true, true],
            'pharmacy on, user may not see the visit' => [false, true, false],
            'pharmacy off' => [true, false, false],
            'pharmacy off, user may not see the visit' => [false, false, false],
        ];
    }
}
