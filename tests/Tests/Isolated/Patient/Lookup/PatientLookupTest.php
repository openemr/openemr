<?php

/**
 * Isolated tests for the live patient search: which searches run, how their patients are
 * merged and ordered, and what each row shows. The SQL itself is checked against a database
 * in PatientLookupDatabaseTest.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Patient\Lookup;

use OpenEMR\Events\PatientFinder\PatientFinderFilterEvent;
use OpenEMR\Patient\Lookup\PatientLookup;
use OpenEMR\Patient\Lookup\PatientLookupRestriction;
use OpenEMR\Patient\Lookup\PatientLookupTerm;
use OpenEMR\Patient\Lookup\PatientMatch;
use OpenEMR\Services\PatientFinder\PatientFinderQueryBuilder;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

#[Group('isolated')]
final class PatientLookupTest extends TestCase
{
    /** @var list<array{string, array<int, string|int>}> */
    private array $queries = [];

    /** @var list<list<array<string, mixed>>> the rows each search returns, in turn */
    private array $answers = [];

    private EventDispatcher $dispatcher;

    protected function setUp(): void
    {
        $this->dispatcher = new EventDispatcher();
    }

    #[Test]
    public function aNameIsSearchedAsANameAndAsAnId(): void
    {
        $this->answers = [[self::row(1, 'Smith', 'Jo')], [self::row(2, 'Brown', 'Al', pubpid: 'SMI9')]];

        $result = $this->lookup()->find(self::term('smi'));

        $this->assertCount(2, $this->queries);
        $this->assertStringContainsString('lname LIKE ?', $this->queries[0][0]);
        $this->assertStringContainsString('`pubpid` LIKE ?', $this->queries[1][0]);
        $this->assertSame(['Brown, Al', 'Smith, Jo'], self::names($result->patients));
        $this->assertFalse($result->more);
    }

    #[Test]
    public function aPatientFoundTwiceIsListedOnce(): void
    {
        $this->answers = [[self::row(1, 'Smith', 'Jo')], [self::row(1, 'Smith', 'Jo')]];

        $this->assertCount(1, $this->lookup()->find(self::term('smi'))->patients);
    }

    #[Test]
    public function inactiveAndDeceasedPatientsComeLast(): void
    {
        $this->answers = [[
            self::row(1, 'Adams', 'Al', active: 0),
            self::row(2, 'Baker', 'Bo', active: 0, deceased: 1),
            self::row(3, 'Young', 'Cy'),
        ], []];

        $patients = $this->lookup()->find(self::term('ab'))->patients;

        $this->assertSame(['Young, Cy', 'Adams, Al', 'Baker, Bo'], self::names($patients));
        $this->assertTrue($patients[1]->inactive);
        $this->assertFalse($patients[1]->deceased);
        $this->assertTrue($patients[2]->deceased);
    }

    #[Test]
    public function eachSearchSortsTheAvailablePatientsFirstThenByName(): void
    {
        $this->answers = [[], []];

        $this->lookup()->find(self::term('smi'));

        $this->assertStringContainsString(
            'ORDER BY ((patient_data.active = 0 OR IFNULL(YEAR(patient_data.deceased_date), 0) > 0)) ASC, lname ASC, fname ASC, mname ASC LIMIT ? OFFSET ?',
            $this->queries[0][0]
        );
        $this->assertSame([PatientLookup::LIMIT + 1, 0], array_slice($this->queries[0][1], -2));
    }

    #[Test]
    public function anIdSearchSortsTheWholeIdFirst(): void
    {
        $this->answers = [[], []];

        $this->lookup()->find(self::term('smi'));

        $this->assertStringNotContainsString('CHAR_LENGTH', $this->queries[0][0]);
        $this->assertStringContainsString(
            'ORDER BY ((CHAR_LENGTH(TRIM(patient_data.pubpid)) > 3)) ASC, ((patient_data.active = 0 OR ',
            $this->queries[1][0]
        );
    }

    #[Test]
    public function aPatientWhoseWholeIdWasTypedIsListedFirst(): void
    {
        $this->answers = [[
            self::row(1, 'Adams', 'Al', pubpid: '120'),
            self::row(2, 'Young', 'Cy', pubpid: '12', active: 0),
            self::row(3, 'Baker', 'Bo', pubpid: '121'),
        ]];

        $patients = $this->lookup()->find(self::term('12'))->patients;

        $this->assertSame(['Young, Cy', 'Adams, Al', 'Baker, Bo'], self::names($patients));
    }

    #[Test]
    public function aWholeIdIsKeptWhenAnotherSearchFillsTheList(): void
    {
        $phones = [];
        for ($pid = 1; $pid <= PatientLookup::LIMIT; $pid++) {
            $phones[] = self::row($pid, 'Adams', 'Al', cell: '555-123-4000');
        }
        $this->answers = [$phones, [self::row(99, 'Young', 'Cy', pubpid: '1234')]];

        $result = $this->lookup()->find(self::term('1234'));

        $this->assertSame(99, $result->patients[0]->pid);
        $this->assertCount(PatientLookup::LIMIT, $result->patients);
        $this->assertTrue($result->more);
    }

    #[Test]
    public function morePatientsThanAreListedSaySo(): void
    {
        $rows = [];
        for ($pid = 1; $pid <= PatientLookup::LIMIT + 1; $pid++) {
            $rows[] = self::row($pid, 'Smith', 'P' . str_pad((string) $pid, 2, '0', STR_PAD_LEFT));
        }
        $this->answers = [$rows, []];

        $result = $this->lookup()->find(self::term('smi'));

        $this->assertCount(PatientLookup::LIMIT, $result->patients);
        $this->assertTrue($result->more);
    }

    #[Test]
    public function twoSearchesTogetherFindingMoreThanAreListedSaySo(): void
    {
        $first = [];
        $second = [];
        for ($pid = 1; $pid <= PatientLookup::LIMIT; $pid++) {
            $first[] = self::row($pid, 'Smith', 'A');
            $second[] = self::row($pid + 100, 'Smith', 'B');
        }
        $this->answers = [$first, $second];

        $result = $this->lookup()->find(self::term('smi'));

        $this->assertCount(PatientLookup::LIMIT, $result->patients);
        $this->assertTrue($result->more);
    }

    #[Test]
    public function aPhoneSearchShowsTheNumberItMatched(): void
    {
        $this->answers = [[self::row(1, 'Smith', 'Jo', cell: '555-111-2222', home: '(555) 444-3333')], []];

        $patients = $this->lookup()->find(self::term('444-3333'))->patients;

        $this->assertSame('(555) 444-3333', $patients[0]->phone);
        $this->assertStringContainsString('REPLACE(', $this->queries[0][0]);
        $this->assertContains('%4443333%', $this->queries[0][1]);
    }

    #[Test]
    public function aPatientFoundByPhoneAndDobShowsTheNumberItMatched(): void
    {
        $row = self::row(1, 'Smith', 'Jo', cell: '212-555-0100', home: '555-314-1980');
        $this->answers = [[$row], [$row], []];

        $patients = $this->lookup()->find(self::term('3/14/1980'))->patients;

        $this->assertCount(1, $patients);
        $this->assertSame('555-314-1980', $patients[0]->phone);
    }

    #[Test]
    public function aMatchedEmergencyContactNumberIsShown(): void
    {
        $this->answers = [[self::row(1, 'Smith', 'Jo', cell: '212-555-0100', contact: '555-444-3333')], []];

        $this->assertSame('555-444-3333', $this->lookup()->find(self::term('444-3333'))->patients[0]->phone);
    }

    #[Test]
    public function aNumberTypedWithItsCountryCodeShowsTheNumberStoredWithout(): void
    {
        $this->answers = [[self::row(1, 'Smith', 'Jo', cell: '212-555-0100', home: '555-444-3333')], []];

        $this->assertSame('555-444-3333', $this->lookup()->find(self::term('+1 555 444 3333'))->patients[0]->phone);
    }

    #[Test]
    public function otherwiseTheFirstNumberOnFileIsShown(): void
    {
        $this->answers = [[self::row(1, 'Smith', 'Jo', cell: '', home: '555-444-3333', biz: '555-999-0000')], []];

        $this->assertSame('555-444-3333', $this->lookup()->find(self::term('smi'))->patients[0]->phone);
    }

    #[Test]
    public function aMissingOrZeroDobIsNone(): void
    {
        $this->answers = [[self::row(1, 'Smith', 'Jo', dob: null), self::row(2, 'Smith', 'Al', dob: '0000-00-00')], []];

        $patients = $this->lookup()->find(self::term('smi'))->patients;

        $this->assertNull($patients[0]->dob);
        $this->assertNull($patients[1]->dob);
    }

    #[Test]
    public function aRowWithoutAPatientIsSkipped(): void
    {
        $this->answers = [[['pid' => null, 'lname' => 'Ghost'], self::row(1, 'Smith', 'Jo')], []];

        $this->assertSame(['Smith, Jo'], self::names($this->lookup()->find(self::term('smi'))->patients));
    }

    #[Test]
    public function aTermWithNoSearchRunsNone(): void
    {
        $result = $this->lookup()->find(self::term('12', ssn: true));

        $this->assertSame([], $this->queries);
        $this->assertSame([], $result->patients);
        $this->assertFalse($result->more);
        $this->assertTrue($result->incomplete);
    }

    #[Test]
    public function thePatientFindersFilterHidesTheSamePatientsHere(): void
    {
        $this->dispatcher->addListener(
            PatientFinderFilterEvent::EVENT_HANDLE,
            static function (PatientFinderFilterEvent $event): void {
                $event->getBoundFilter()->setFilterClause('patient_data.pid <> ?');
                $event->getBoundFilter()->addBoundValue(99);
            }
        );
        $this->answers = [[]];

        $this->lookup()->find(self::term('3/14/1980'));

        $this->assertStringContainsString('( patient_data.pid <> ? )', $this->queries[0][0]);
        $this->assertContains(99, $this->queries[0][1]);
        $this->assertStringContainsString('`DOB` LIKE ?', $this->queries[1][0]);
    }

    #[Test]
    public function aRestrictedUserSearchesOnlyTheirFacilitysPatients(): void
    {
        $this->dispatcher->addListener(
            PatientFinderFilterEvent::EVENT_HANDLE,
            static function (PatientFinderFilterEvent $event): void {
                $event->getBoundFilter()->setFilterClause('patient_data.pid <> ?');
                $event->getBoundFilter()->addBoundValue(99);
            }
        );
        $this->answers = [[], []];

        $this->lookup(self::restriction(byId: false))->find(self::term('smi'));

        // The name search: the module's filter and the facility, in that order.
        $this->assertStringContainsString(
            "( ( patient_data.pid <> ? ) AND ( patient_data.`care_team_facility` = ( SELECT facility_id FROM users WHERE username = ? ) OR patient_data.`care_team_facility` = '' ) )",
            $this->queries[0][0]
        );
        $this->assertSame([99, 'jdoe'], array_slice($this->queries[0][1], 0, 2));
        // The ID search is not restricted unless pt_restrict_by_id is on.
        $this->assertStringNotContainsString('care_team_facility', $this->queries[1][0]);
    }

    #[Test]
    public function anIdSearchIsRestrictedWhenTheSettingSaysSo(): void
    {
        $this->answers = [[], []];

        $this->lookup(self::restriction(byId: true))->find(self::term('smi'));

        $this->assertStringContainsString('care_team_facility', $this->queries[1][0]);
    }

    private static function restriction(bool $byId): PatientLookupRestriction
    {
        return PatientLookupRestriction::fromSettings(
            'care_team_facility',
            false,
            $byId,
            'jdoe',
            static fn(string $field): string => '`' . $field . '`',
        );
    }

    private function lookup(?PatientLookupRestriction $restriction = null): PatientLookup
    {
        return new PatientLookup(
            $this->dispatcher,
            new PatientFinderQueryBuilder(
                static fn(string $column, array $tables): string => '`' . $column . '`',
                static fn(string $date): string => $date,
            ),
            $restriction ?? PatientLookupRestriction::none(),
            function (string $sql, array $binds): array {
                $this->queries[] = [$sql, $binds];
                return array_shift($this->answers) ?? [];
            },
        );
    }

    private static function term(string $text, bool $ssn = false): PatientLookupTerm
    {
        $term = PatientLookupTerm::parse($text, $ssn);
        self::assertNotNull($term);
        return $term;
    }

    /**
     * @return array<string, mixed>
     */
    private static function row(
        int $pid,
        string $lname,
        string $fname,
        string $pubpid = '',
        ?string $dob = '1980-03-14',
        string $cell = '',
        string $home = '',
        string $biz = '',
        string $contact = '',
        int $active = 1,
        int $deceased = 0,
    ): array {
        return [
            'pid' => $pid,
            'lname' => $lname,
            'fname' => $fname,
            'mname' => '',
            'DOB' => $dob,
            'phone_cell' => $cell,
            'phone_home' => $home,
            'phone_biz' => $biz,
            'phone_contact' => $contact,
            'pubpid' => $pubpid,
            'lookup_listed_last' => ($active === 0 || $deceased === 1) ? 1 : 0,
            'lookup_deceased' => $deceased,
            PatientFinderQueryBuilder::ACTIVE_ALIAS => $active,
        ];
    }

    /**
     * @param list<PatientMatch> $patients
     * @return list<string>
     */
    private static function names(array $patients): array
    {
        return array_map(static fn(PatientMatch $patient): string => $patient->name(), $patients);
    }
}
