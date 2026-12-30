<?php

/**
 * Isolated tests for one patient a live patient search found.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Patient\Lookup;

use OpenEMR\Patient\Lookup\PatientMatch;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class PatientMatchTest extends TestCase
{
    #[Test]
    public function theNameIsLastThenFirstAndMiddle(): void
    {
        $this->assertSame('Smith, Jo Ann', self::match(mname: 'Ann')->name());
        $this->assertSame('Smith, Jo', self::match()->name());
        $this->assertSame('Smith', self::match(fname: '')->name());
    }

    #[Test]
    public function inactiveAndDeceasedPatientsAreListedLast(): void
    {
        $this->assertFalse(self::match()->listedLast());
        $this->assertTrue(self::match(inactive: true)->listedLast());
        $this->assertTrue(self::match(deceased: true)->listedLast());
    }

    #[Test]
    public function theBrowserGetsTheDobAsStoredAndAsShown(): void
    {
        $row = self::match()->toArray(static fn(string $date): string => 'shown ' . $date);
        $this->assertSame([
            'pid' => 7,
            'externalId' => 'P7',
            'lname' => 'Smith',
            'fname' => 'Jo',
            'name' => 'Smith, Jo',
            'dob' => '1980-03-14',
            'dobText' => 'shown 1980-03-14',
            'phone' => '555-444-3333',
            'inactive' => false,
            'deceased' => false,
        ], $row);
    }

    #[Test]
    public function aPatientWithNoDobHasNone(): void
    {
        $row = self::match(dob: null)->toArray(static fn(string $date): string => self::fail('nothing to format'));
        $this->assertSame('', $row['dob']);
        $this->assertSame('', $row['dobText']);
    }

    private static function match(
        string $fname = 'Jo',
        string $mname = '',
        ?string $dob = '1980-03-14',
        bool $inactive = false,
        bool $deceased = false,
    ): PatientMatch {
        return new PatientMatch(7, 'P7', 'Smith', $fname, $mname, $dob, '555-444-3333', $inactive, $deceased);
    }
}
