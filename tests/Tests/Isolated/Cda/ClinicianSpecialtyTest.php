<?php

/**
 * Tests which specialty a C-CDA states for a clinician.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Cda;

use OpenEMR\Cda\ClinicianSpecialty;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ClinicianSpecialtyTest extends TestCase
{
    /**
     * @return array<string, array{array<string, ?string>, string, string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function detailsProvider(): array
    {
        $physicianType = ['physician_type' => 'Attending physician', 'physician_type_code' => '405279007'];

        return [
            'a taxonomy code wins' => [
                ['provider_role_code' => '207Q00000X', 'provider_role_title' => 'Family Medicine'] + $physicianType,
                '207Q00000X',
                'Family Medicine',
                '2.16.840.1.114222.4.11.1066',
            ],
            'a taxonomy code that is not on the list has no title' => [
                ['provider_role_code' => '207Q00000X', 'provider_role_title' => null] + $physicianType,
                '207Q00000X',
                '',
                '2.16.840.1.114222.4.11.1066',
            ],
            'the physician type stands in' => [
                ['provider_role_code' => ''] + $physicianType,
                '405279007',
                'Attending physician',
                '2.16.840.1.113883.6.96',
            ],
            'no specialty' => [[], '', '', '2.16.840.1.113883.6.96'],
        ];
    }

    /**
     * @param array<string, ?string> $details
     */
    #[DataProvider('detailsProvider')]
    public function testSpecialtyComesFromTheUserDetails(
        array $details,
        string $code,
        string $title,
        string $system
    ): void {
        $specialty = ClinicianSpecialty::fromUserDetails($details);

        self::assertSame([$code, $title, $system], [$specialty->code, $specialty->title, $specialty->system]);
    }
}
