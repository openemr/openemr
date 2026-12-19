<?php

/**
 * Isolated tests for claim place-of-service validation messages.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OpenEMR Contributors
 * @copyright Copyright (c) 2026 OpenEMR Contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing;

use OpenEMR\Billing\Claim;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
class ClaimPlaceOfServiceValidationTest extends TestCase
{
    public function testEncounterAndFacilityMismatchIsLoggedAsWarning(): void
    {
        $messages = Claim::buildPlaceOfServiceValidationMessages('21', '31', 123);

        $this->assertSame(
            ['*** Warning: Encounter 123 POS 21 differs from service facility POS 31; check the encounter POS or Admin > Facilities.'],
            $messages
        );
    }

    public function testPharmacyPlaceOfServiceIsLoggedAsWarningWhenFacilityIsNotPharmacy(): void
    {
        $messages = Claim::buildPlaceOfServiceValidationMessages('1', '31', 123);

        $this->assertSame(
            ['*** Warning: Encounter 123 uses POS 01 (Pharmacy), but the service facility POS is 31; check the encounter POS or Admin > Facilities.'],
            $messages
        );
    }

    public function testMissingEncounterAndFacilityPlaceOfServiceIsLoggedAsError(): void
    {
        $messages = Claim::buildPlaceOfServiceValidationMessages('', null, 123);

        $this->assertSame(
            [
                '*** Error: Encounter 123 POS is not set and service facility POS is not set; '
                . 'set POS on the encounter or for the service facility under Admin > Facilities.'
            ],
            $messages
        );
    }

    public function testZeroPlaceholdersAreMissingButSingleDigitCodesRemainValid(): void
    {
        $missing = Claim::buildPlaceOfServiceValidationMessages('', null, 123);
        $this->assertSame($missing, Claim::buildPlaceOfServiceValidationMessages('0', null, 123));
        $this->assertSame($missing, Claim::buildPlaceOfServiceValidationMessages('00', 0, 123));
        $this->assertSame([], Claim::buildPlaceOfServiceValidationMessages('1', '01', 123));
        $this->assertSame([], Claim::buildPlaceOfServiceValidationMessages('0', '21', 123));
        $this->assertStringContainsString(
            'clear its placeholder',
            Claim::buildPlaceOfServiceValidationMessages('00', '21', 123)[0]
        );
    }

    public function testMatchingPlaceOfServiceAndFacilityFallbackDoNotLogWarnings(): void
    {
        $this->assertSame([], Claim::buildPlaceOfServiceValidationMessages('21', '21', 123));
        $this->assertSame([], Claim::buildPlaceOfServiceValidationMessages(null, '21', 123));
        $this->assertSame([], Claim::buildPlaceOfServiceValidationMessages('01', '01', 123));

        $this->assertSame(
            ['*** Warning: Encounter 123 POS 21 differs from service facility POS not set; check the encounter POS or Admin > Facilities.'],
            Claim::buildPlaceOfServiceValidationMessages('21', null, 123)
        );
    }
}
