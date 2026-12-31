<?php

/**
 * A C-CDA is not produced when some of its data could not be read
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\CareCoordination\Model;

use Carecoordination\Model\CcdaGenerator;
use Carecoordination\Model\CcdaServiceConnectionException;
use Carecoordination\Model\EncounterccdadispatchTable;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Tests\Fixtures\FunctionalStatusFixtureManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CcdaIncompleteExportTest extends TestCase
{
    private FunctionalStatusFixtureManager $fixtures;
    private int $pid;

    /** @var list<int> */
    private array $personIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new FunctionalStatusFixtureManager();
        $this->pid = $this->fixtures->createTestPatient()['pid'];
    }

    protected function tearDown(): void
    {
        $deleteRelations = <<<'SQL'
        DELETE FROM contact_relation
        WHERE contact_id IN (
            SELECT id FROM contact
            WHERE foreign_table_name = 'patient_data' AND foreign_id = ?
        )
        SQL;
        QueryUtils::sqlStatementThrowException($deleteRelations, [$this->pid]);
        $deleteContact = 'DELETE FROM contact WHERE foreign_table_name = ? AND foreign_id = ?';
        QueryUtils::sqlStatementThrowException($deleteContact, ['patient_data', $this->pid]);
        foreach ($this->personIds as $personId) {
            QueryUtils::sqlStatementThrowException($deleteContact, ['person', $personId]);
            QueryUtils::sqlStatementThrowException('DELETE FROM person WHERE id = ?', [$personId]);
        }
        QueryUtils::sqlStatementThrowException('DELETE FROM form_history_sdoh WHERE pid = ?', [$this->pid]);
        $this->fixtures->removeFixtures();
        parent::tearDown();
    }

    public function testARelationToAMissingPersonDoesNotHideTheOthers(): void
    {
        $contactId = $this->insertPatientContact();
        $missing = $this->insertPerson('Missing');
        $this->insertRelation($contactId, $missing, 1);
        $this->insertRelation($contactId, $this->insertPerson('Remaining'), 2);
        QueryUtils::sqlStatementThrowException('DELETE FROM person WHERE id = ?', [$missing]);

        $related = (new EncounterccdadispatchTable())->getRelatedPersons($this->pid);

        self::assertSame(['Remaining'], array_column($related, 'first_name'));
    }

    public function testRelatedPersonsThatCannotBeReadStopTheExport(): void
    {
        $this->insertPatientContact();
        $table = new EncounterccdadispatchTable();

        // Hides the real table from this connection only, so the query for the relations fails.
        QueryUtils::sqlStatementThrowException('CREATE TEMPORARY TABLE contact_relation (unrelated int)');
        try {
            $this->expectException(SqlQueryException::class);
            $table->getRelatedPersons($this->pid);
        } finally {
            QueryUtils::sqlStatementThrowException('DROP TEMPORARY TABLE contact_relation');
        }
    }

    public function testASocialHistoryAssessmentThatCannotBeBuiltStopsTheExport(): void
    {
        QueryUtils::sqlInsert(
            "INSERT INTO form_history_sdoh (pid, assessment_date, food_insecurity) VALUES (?, '2026-01-15', 'at_risk')",
            [$this->pid]
        );
        // With no care plan, only the assessment asks for an author.
        $table = $this->getMockBuilder(EncounterccdadispatchTable::class)
            ->onlyMethods(['getAuthorXmlForRecord'])
            ->getMock();
        $failure = new SqlQueryException('SELECT 1', 'the query failed');
        $table->expects(self::once())->method('getAuthorXmlForRecord')->willThrowException($failure);

        $this->expectExceptionObject($failure);
        $table->getPlanOfCare($this->pid, null);
    }

    /**
     * @return array<string, array{\Throwable}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function gatheringFailures(): array
    {
        return [
            'a failed query' => [new SqlQueryException('SELECT 1', 'the query failed')],
            'a defect' => [new \TypeError('unexpected value')],
        ];
    }

    #[DataProvider('gatheringFailures')]
    public function testAFailureToGatherTheDataIsReportedAsAFailedExport(\Throwable $failure): void
    {
        $table = $this->createMock(EncounterccdadispatchTable::class);
        $table->method('getPatientdata')->willThrowException($failure);
        $table->expects(self::never())->method('logCCDA');

        try {
            (new CcdaGenerator($table))->generate(
                $this->pid,
                null,
                '',
                false,
                true,
                false,
                'allergies',
                'continuity_care_document',
                'patient',
                '',
                'ccd',
                '',
                ['date_start' => null, 'date_end' => null]
            );
            self::fail('The export should have failed.');
        } catch (CcdaServiceConnectionException $e) {
            self::assertSame($failure, $e->getPrevious());
        }
    }

    private function insertPatientContact(): int
    {
        return QueryUtils::sqlInsert(
            "INSERT INTO contact (foreign_table_name, foreign_id) VALUES ('patient_data', ?)",
            [$this->pid]
        );
    }

    private function insertPerson(string $firstName): int
    {
        $personId = QueryUtils::sqlInsert("INSERT INTO person (first_name, last_name) VALUES (?, 'Relative')", [$firstName]);
        $this->personIds[] = $personId;

        return $personId;
    }

    private function insertRelation(int $contactId, int $personId, int $priority): void
    {
        QueryUtils::sqlInsert(
            "INSERT INTO contact_relation (contact_id, target_table, target_id, contact_priority) VALUES (?, 'person', ?, ?)",
            [$contactId, $personId, $priority]
        );
    }
}
