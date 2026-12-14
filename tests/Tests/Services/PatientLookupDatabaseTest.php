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

    protected function setUp(): void
    {
        $this->removePatients();
        $this->addPatient(0, 'Ann', '1980-03-14', '(555) 014-0001', 'ZQL-A1', '111-22-0001');
        $this->addPatient(1, 'Bea', '1981-04-15', '555 014 0002', 'ZQL-B2', '111-22-0002', active: 0);
        $this->addPatient(2, 'Cal', '1982-05-16', '555.014.0003', 'ZQL-C3', '111-22-0003', active: 0, deceased: '2025-01-02 00:00:00');
        $this->addPatient(3, 'Dee', null, '', 'ZQL-D4', '');
    }

    protected function tearDown(): void
    {
        $this->removePatients();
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
    public function theLastDigitsOfAnSsnFindTheirPatient(): void
    {
        $this->assertSame(['Bea'], self::firstNames($this->ours($this->find('22-0002', ssn: true))));
    }

    /**
     * @return list<PatientMatch>
     */
    private function find(string $text, bool $ssn = false): array
    {
        $term = PatientLookupTerm::parse($text, $ssn);
        $this->assertNotNull($term);
        $lookup = new PatientLookup(new EventDispatcher(), new PatientFinderQueryBuilder(), QueryUtils::fetchRecords(...));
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
    ): void {
        QueryUtils::sqlInsert(
            <<<'SQL'
            INSERT INTO patient_data (
                pid, lname, fname, DOB, phone_home, pubpid, ss, active, deceased_date
            )
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            SQL,
            [self::FIRST_PID + $offset, self::LNAME, $fname, $dob, $phone, $pubpid, $ss, $active, $deceased]
        );
    }

    private function removePatients(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM patient_data WHERE lname = ?', [self::LNAME]);
    }
}
