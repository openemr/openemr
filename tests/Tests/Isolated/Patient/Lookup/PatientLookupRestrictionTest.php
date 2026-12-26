<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Patient\Lookup;

use OpenEMR\Patient\Lookup\PatientLookupRestriction;
use OpenEMR\Services\PatientFinder\PatientFinderSearchMode as Mode;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class PatientLookupRestrictionTest extends TestCase
{
    #[Test]
    public function noFieldRestrictsNothing(): void
    {
        $this->assertNull(self::restriction('')->clauseFor(Mode::Name));
        $this->assertNull(PatientLookupRestriction::none()->clauseFor(Mode::Phone));
    }

    #[Test]
    public function theAdminIsRestrictedOnlyWhenTheSettingSaysSo(): void
    {
        $this->assertNull(self::restriction('genericval1', user: 'admin')->clauseFor(Mode::Name));
        $this->assertNotNull(self::restriction('genericval1', user: 'admin', restrictAdmin: true)->clauseFor(Mode::Name));
    }

    #[Test]
    public function everySearchButTheIdIsRestricted(): void
    {
        $restriction = self::restriction('genericval1');
        foreach ([Mode::Name, Mode::Dob, Mode::Phone, Mode::Ssn] as $mode) {
            $this->assertSame(
                [
                    "( patient_data.`genericval1` = ( SELECT facility_id FROM users WHERE username = ? ) OR patient_data.`genericval1` = '' )",
                    ['jdoe'],
                ],
                $restriction->clauseFor($mode),
            );
        }
        $this->assertNull($restriction->clauseFor(Mode::ExternalId));
        $this->assertNotNull(self::restriction('genericval1', byId: true)->clauseFor(Mode::ExternalId));
    }

    #[Test]
    public function aFieldThatIsNotAColumnNameIsRefused(): void
    {
        $this->expectException(\DomainException::class);
        PatientLookupRestriction::fromSettings('x` OR 1', false, false, 'jdoe', static fn(string $field): string => $field);
    }

    private static function restriction(
        string $field,
        string $user = 'jdoe',
        bool $restrictAdmin = false,
        bool $byId = false,
    ): PatientLookupRestriction {
        return PatientLookupRestriction::fromSettings(
            $field,
            $restrictAdmin,
            $byId,
            $user,
            static fn(string $field): string => '`' . $field . '`',
        );
    }
}
