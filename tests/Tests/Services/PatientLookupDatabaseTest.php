<?php

/**
 * The live patient search run against stored patient_data rows, to check the SQL it builds
 * finds patients by name, DOB, phone, ID and SSN, and lists inactive and deceased ones last.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Patient\Lookup\PatientLookup;
use OpenEMR\Patient\Lookup\PatientLookupRestriction;
use OpenEMR\Patient\Lookup\PatientLookupTerm;
use OpenEMR\Patient\Lookup\PatientMatch;
use OpenEMR\Services\PatientFinder\PatientFinderQueryBuilder;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class PatientLookupDatabaseTest extends TestCase
{
    /** Patient numbers well above what the test database hands out. */
    private const FIRST_PID = 990100001;

    /** A last name no other patient has. */
    private const LNAME = 'Zqlookupname';

    /** A user restricted to a facility, and the facilities its patients are in. */
    private const USER = 'zqlookupuser';

    private const USER_FACILITY = 999997;

    private const OTHER_FACILITY = 999998;

    protected function setUp(): void
    {
        $this->removePatients();
        $this->addPatient(0, 'Ann', '1980-03-14', '(555) 014-0001', 'ZQL-A1', '111-22-0001');
        $this->addPatient(1, 'Bea', '1981-04-15', '555 014 0002', 'ZQL-B2', '111-22-0002', active: 0, facility: (string) self::USER_FACILITY);
        $this->addPatient(2, 'Cal', '1982-05-16', '555.014.0003', 'ZQL-C3', '111-22-0003', active: 0, deceased: '2025-01-02 00:00:00', facility: (string) self::OTHER_FACILITY);
        $this->addPatient(3, 'Dee', null, '', 'ZQL-D4', '');
        QueryUtils::sqlInsert('INSERT INTO users (username, facility_id) VALUES (?, ?)', [self::USER, self::USER_FACILITY]);
    }

    protected function tearDown(): void
    {
        $this->removePatients();
    }

    #[Test]
    public function aRestrictedUserFindsOnlyThePatientsOfTheirFacilityOrNone(): void
    {
        $restriction = self::restriction(byId: true);
        $this->assertSame(['Ann', 'Dee', 'Bea'], self::firstNames($this->find(self::LNAME, restriction: $restriction)));
        $this->assertSame([], $this->ours($this->find('1982-05-16', restriction: $restriction)));
        $this->assertSame([], $this->ours($this->find('555.014.0003', restriction: $restriction)));
        $this->assertSame([], $this->ours($this->find('ZQL-C3', restriction: $restriction)));
        $this->assertSame([], $this->ours($this->find('22-0003', ssn: true, restriction: $restriction)));
        $this->assertSame(['Bea'], self::firstNames($this->ours($this->find('1981-04-15', restriction: $restriction))));
    }

    #[Test]
    public function anIdSearchIsNotRestrictedUnlessTheSettingSaysSo(): void
    {
        $restriction = self::restriction(byId: false);
        $this->assertSame(['Cal'], self::firstNames($this->ours($this->find('ZQL-C3', restriction: $restriction))));
        $this->assertSame([], $this->ours($this->find('555.014.0003', restriction: $restriction)));
    }

    private static function restriction(bool $byId): PatientLookupRestriction
    {
        return PatientLookupRestriction::fromSettings(
            'genericval1',
            false,
            $byId,
            self::USER,
            static fn(string $field): string => escape_sql_column_name($field, ['patient_data'], false, true),
        );
    }

    #[Test]
    public function aNameFindsActivePatientsFirst(): void
    {
        $patients = $this->find(self::LNAME);

        $this->assertSame(['Ann', 'Dee', 'Bea', 'Cal'], self::firstNames($patients));
        $this->assertFalse($patients[0]->listedLast());
        $this->assertTrue($patients[2]->inactive);
        $this->assertFalse($patients[2]->deceased);
        $this->assertTrue($patients[3]->deceased);
        $this->assertNull($patients[1]->dob);
    }

    #[Test]
    public function lastCommaFirstFindsOnePatient(): void
    {
        $this->assertSame(['Bea'], self::firstNames($this->find(self::LNAME . ', Be')));
    }

    #[Test]
    public function theStartOfALaterWordOfANameFindsItsPatient(): void
    {
        $this->addPatient(4, "O'Zqbrien", null, '', 'ZQL-E5', '');
        $this->addPatient(5, 'Mary Zqann', null, '', 'ZQL-F6', '');
        $this->addPatient(6, 'Jo-Zqbeth', null, '', 'ZQL-G7', '');

        $this->assertSame(["O'Zqbrien"], self::firstNames($this->find('zqbrien')));
        $this->assertSame(['Mary Zqann'], self::firstNames($this->find(self::LNAME . ', zqann')));
        $this->assertSame(['Jo-Zqbeth'], self::firstNames($this->find('jo zqbeth')));
        // The middle of a word is not its start.
        $this->assertSame([], $this->ours($this->find('qbrien')));
    }

    #[Test]
    public function aDobFindsItsPatient(): void
    {
        $patients = $this->find('1981-04-15');

        $this->assertContains('Bea', self::firstNames($patients));
        $this->assertSame('1981-04-15', $this->ours($patients)[0]->dob);
    }

    #[Test]
    public function aPhoneNumberFindsItsPatientHoweverItIsTyped(): void
    {
        $patients = $this->ours($this->find('555-014-0003'));

        $this->assertSame(['Cal'], self::firstNames($patients));
        $this->assertSame('555.014.0003', $patients[0]->phone);
    }

    #[Test]
    public function anIdFindsItsPatient(): void
    {
        $this->assertSame(['Dee'], self::firstNames($this->ours($this->find('ZQL-D'))));
    }

    #[Test]
    public function anIdThatLooksLikeADateFindsItsPatient(): void
    {
        $this->addPatient(4, 'Eve', null, '', '9876-54', '');

        $this->assertSame('Eve', $this->find('9876-54')[0]->fname);
    }

    #[Test]
    public function aWholeIdIsFoundFirstHoweverManyLongerIdsStartWithIt(): void
    {
        for ($i = 0; $i <= PatientLookup::LIMIT; $i++) {
            $this->addPatient(10 + $i, 'Abe', null, '', 'ZQL-C3' . $i, '');
        }

        $patients = $this->find('zql-c3');

        $this->assertSame('Cal', $patients[0]->fname);
        $this->assertCount(PatientLookup::LIMIT, $patients);
    }

    #[Test]
    public function theLastDigitsOfAnSsnFindTheirPatient(): void
    {
        $this->assertSame(['Bea'], self::firstNames($this->ours($this->find('22-0002', ssn: true))));
    }

    /**
     * @return list<PatientMatch>
     */
    private function find(string $text, bool $ssn = false, ?PatientLookupRestriction $restriction = null): array
    {
        $term = PatientLookupTerm::parse($text, $ssn);
        $this->assertNotNull($term);
        $lookup = new PatientLookup(new EventDispatcher(), new PatientFinderQueryBuilder(), $restriction ?? PatientLookupRestriction::none(), QueryUtils::fetchRecords(...));
        return $lookup->find($term)->patients;
    }

    /**
     * Only this test's patients, whatever else the database holds.
     *
     * @param list<PatientMatch> $patients
     * @return list<PatientMatch>
     */
    private function ours(array $patients): array
    {
        return array_values(array_filter($patients, static fn(PatientMatch $patient): bool => $patient->lname === self::LNAME));
    }

    /**
     * @param list<PatientMatch> $patients
     * @return list<string>
     */
    private static function firstNames(array $patients): array
    {
        return array_map(static fn(PatientMatch $patient): string => $patient->fname, $patients);
    }

    private function addPatient(
        int $offset,
        string $fname,
        ?string $dob,
        string $phone,
        string $pubpid,
        string $ss,
        int $active = 1,
        ?string $deceased = null,
        string $facility = '',
    ): void {
        QueryUtils::sqlInsert(
            <<<'SQL'
            INSERT INTO patient_data (
                pid,
                lname,
                fname,
                DOB,
                phone_home,
                pubpid,
                ss,
                active,
                deceased_date,
                genericval1
            )
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            SQL,
            [self::FIRST_PID + $offset, self::LNAME, $fname, $dob, $phone, $pubpid, $ss, $active, $deceased, $facility]
        );
    }

    private function removePatients(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM patient_data WHERE lname = ?', [self::LNAME]);
        QueryUtils::sqlStatementThrowException('DELETE FROM users WHERE username = ?', [self::USER]);
    }
}
