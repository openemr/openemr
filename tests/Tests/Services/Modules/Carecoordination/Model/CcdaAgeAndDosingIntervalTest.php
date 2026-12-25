<?php

/**
 * Tests the ages, dosing intervals and clinicians extracted for a C-CDA.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\CareCoordination\Model;

use Carecoordination\Model\EncounterccdadispatchTable;
use DOMDocument;
use DOMElement;
use DOMXPath;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Tests\Fixtures\FunctionalStatusFixtureManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * DB-backed test of the extraction queries behind the age at onset, the
 * dosing interval, the primary care provider and the author's specialty.
 */
final class CcdaAgeAndDosingIntervalTest extends TestCase
{
    private const CLINICIAN_USERNAME = 'ccda-clinician-fixture';

    private FunctionalStatusFixtureManager $fixtures;

    /** The fixture patient, born 1950-07-23. */
    private int $pid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new FunctionalStatusFixtureManager();
        $this->pid = $this->fixtures->createTestPatient()['pid'];
    }

    protected function tearDown(): void
    {
        $deleteUuids = <<<'SQL'
        DELETE FROM uuid_registry
        WHERE table_name = 'lists' AND uuid IN (
            SELECT uuid FROM lists
            WHERE pid = ?
        )
        SQL;
        QueryUtils::sqlStatementThrowException($deleteUuids, [$this->pid]);
        QueryUtils::sqlStatementThrowException('DELETE FROM lists WHERE pid = ?', [$this->pid]);
        QueryUtils::sqlStatementThrowException('DELETE FROM prescriptions WHERE patient_id = ?', [$this->pid]);
        $deleteMembers = <<<'SQL'
        DELETE FROM care_team_member
        WHERE care_team_id IN (
            SELECT id FROM care_teams
            WHERE pid = ?
        )
        SQL;
        QueryUtils::sqlStatementThrowException($deleteMembers, [$this->pid]);
        QueryUtils::sqlStatementThrowException('DELETE FROM care_teams WHERE pid = ?', [$this->pid]);
        QueryUtils::sqlStatementThrowException('DELETE FROM users WHERE username = ?', [self::CLINICIAN_USERNAME]);
        $this->fixtures->removeFixtures();
        parent::tearDown();
    }

    /**
     * @return array<string, array{string, ?int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function ageProvider(): array
    {
        return [
            'day before a birthday' => ['2000-07-22 23:59:59', 49],
            'birthday' => ['2000-07-23 00:00:00', 50],
            'more than half a year past a birthday' => ['2001-03-01 08:30:00', 50],
            'date without a time' => ['2001-03-01', 50],
            'day of birth' => ['1950-07-23', 0],
            'before birth' => ['1949-01-01', null],
        ];
    }

    #[DataProvider('ageProvider')]
    public function testAgeCountsCompletedYears(string $date, ?int $expected): void
    {
        self::assertSame($expected, (new EncounterccdadispatchTable())->getAge($this->pid, $date));
    }

    public function testAgeIsUnknownWithoutABirthDate(): void
    {
        QueryUtils::sqlStatementThrowException('UPDATE patient_data SET DOB = NULL WHERE pid = ?', [$this->pid]);

        self::assertNull((new EncounterccdadispatchTable())->getAge($this->pid, '2001-03-01'));
    }

    /**
     * @return array<string, array{?string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function onsetProvider(): array
    {
        return [
            'known onset' => ['2001-03-01 00:00:00', '50'],
            'unknown onset' => [null, ''],
        ];
    }

    #[DataProvider('onsetProvider')]
    public function testProblemStatesTheAgeAtOnsetOnlyWithAnOnsetDate(?string $begdate, string $expected): void
    {
        $sql = <<<'SQL'
        INSERT INTO lists (pid, type, title, diagnosis, begdate, activity)
        VALUES (?, 'medical_problem', 'Test problem', 'ICD10:I10', ?, 1)
        SQL;
        QueryUtils::sqlStatementThrowException($sql, [$this->pid, $begdate]);

        $xml = (new EncounterccdadispatchTable())->getProblemList($this->pid);

        self::assertSame($expected, $this->valueOf($xml, '/problem_lists/problem/age'));
    }

    /**
     * @return array<string, array{string, string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function intervalProvider(): array
    {
        return [
            'twice daily' => ['1', 'BID', 'b.i.d.'],
            'as needed, which has no code' => ['17', '', 'p.r.n.'],
        ];
    }

    #[DataProvider('intervalProvider')]
    public function testMedicationCarriesTheIntervalCodeAndTitle(string $interval, string $code, string $title): void
    {
        $sql = <<<'SQL'
        INSERT INTO prescriptions
        (
            patient_id,
            drug,
            dosage,
            `interval`,
            start_date,
            active,
            txDate,
            usage_category_title,
            request_intent_title
        )
        VALUES (?, 'Test drug', '1', ?, '2001-03-01', 1, '2001-03-01', '', '')
        SQL;
        QueryUtils::sqlStatementThrowException($sql, [$this->pid, $interval]);

        $xml = (new EncounterccdadispatchTable())->getMedications($this->pid);

        self::assertSame($code, $this->valueOf($xml, '/medications/medication/interval_code'));
        self::assertSame($title, $this->valueOf($xml, '/medications/medication/interval_title'));
    }

    public function testPrimaryCareProviderIsNamedAlongsideACareTeam(): void
    {
        $clinicianId = $this->createClinician();
        QueryUtils::sqlStatementThrowException(
            'UPDATE patient_data SET providerID = ? WHERE pid = ?',
            [$clinicianId, $this->pid]
        );
        $teamId = QueryUtils::sqlInsert(
            "INSERT INTO care_teams (pid, team_name, status) VALUES (?, 'Test team', 'active')",
            [$this->pid]
        );
        QueryUtils::sqlInsert(
            "INSERT INTO care_team_member (care_team_id, user_id, role, status) VALUES (?, ?, 'nurse', 'active')",
            [$teamId, $clinicianId]
        );

        $xml = (new EncounterccdadispatchTable())->getPatientCareTeam($this->pid, null);
        $xml = "<CCDA>$xml</CCDA>";

        self::assertStringContainsString('<care_team>', $xml);
        self::assertSame('Clinician', $this->valueOf($xml, '/CCDA/primary_care_provider/provider/lname'));
        self::assertSame('1111111112', $this->valueOf($xml, '/CCDA/primary_care_provider/provider/npi'));
    }

    public function testAuthorSpecialtyCarriesItsSnomedCodeAndTitle(): void
    {
        $xml = (new EncounterccdadispatchTable())->getAuthorXmlForRecord(
            ['author_id' => $this->createClinician(), 'time' => '2001-03-01 08:30:00'],
            $this->pid,
            null
        );

        self::assertSame('405279007', $this->valueOf($xml, '/author/physician_type_code'));
        self::assertSame('Attending physician', $this->valueOf($xml, '/author/physician_type'));
        self::assertSame('2.16.840.1.113883.6.96', $this->valueOf($xml, '/author/physician_type_system'));
    }

    /** Create a clinician with a SNOMED CT specialty and no taxonomy code. */
    private function createClinician(): int
    {
        $sql = <<<'SQL'
        INSERT INTO users (uuid, username, fname, lname, npi, physician_type, taxonomy)
        VALUES (
            UNHEX(REPLACE(UUID(), '-', '')),
            ?,
            'Test',
            'Clinician',
            '1111111112',
            'attending_physician',
            ''
        )
        SQL;

        return QueryUtils::sqlInsert($sql, [self::CLINICIAN_USERNAME]);
    }

    /** The text of the one element at $path. */
    private function valueOf(string $xml, string $path): string
    {
        $dom = new DOMDocument();
        self::assertTrue($dom->loadXML($xml), 'Extraction must emit valid XML');
        $nodes = (new DOMXPath($dom))->query($path);
        self::assertNotFalse($nodes, 'Query must be valid');
        self::assertSame(1, $nodes->length, "Expected exactly one $path");
        $node = $nodes->item(0);
        self::assertInstanceOf(DOMElement::class, $node);

        return $node->textContent;
    }
}
