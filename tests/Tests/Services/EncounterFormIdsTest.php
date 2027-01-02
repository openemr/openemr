<?php

/**
 * A new encounter form takes an id that no other form of its kind has, whether that form has rows,
 * is only registered, or was numbered from its own table.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services;

use Carecoordination\Model\CarecoordinationTable;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Forms\EncounterFormAccess;
use OpenEMR\Services\Cda\CdaTemplateImportDispose;
use OpenEMR\Services\EncounterFormIds;
use OpenEMR\Services\Forms\CarePlanFormService;
use OpenEMR\Services\FormService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class EncounterFormIdsTest extends TestCase
{
    // A synthetic patient; no patient_data row is needed, and every row made here is removed.
    private const PID = 990672;
    private const ENCOUNTER = 99067201;

    protected function setUp(): void
    {
        $this->removeRows();
        QueryUtils::sqlInsert(
            'INSERT INTO form_encounter (date, pid, encounter) VALUES (?, ?, ?)',
            ['2026-02-01', self::PID, self::ENCOUNTER],
        );
    }

    protected function tearDown(): void
    {
        $this->removeRows();
    }

    /**
     * @return array<string, array{EncounterFormIds, string, literal-string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function forms(): array
    {
        return [
            'care plan' => [
                EncounterFormIds::CarePlan,
                'care_plan',
                'INSERT INTO form_care_plan (id, pid, encounter) VALUES (?, ?, ?)',
            ],
            'clinical notes' => [
                EncounterFormIds::ClinicalNotes,
                'clinical_notes',
                'INSERT INTO form_clinical_notes (form_id, pid, encounter) VALUES (?, ?, ?)',
            ],
            'functional and cognitive status' => [
                EncounterFormIds::FunctionalCognitiveStatus,
                'functional_cognitive_status',
                'INSERT INTO form_functional_cognitive_status (id, pid, encounter) VALUES (?, ?, ?)',
            ],
        ];
    }

    /**
     * @param literal-string $insertRow
     */
    #[Test]
    #[DataProvider('forms')]
    public function theNextIdSkipsOnesInUse(EncounterFormIds $ids, string $formDir, string $insertRow): void
    {
        $last = $ids->next();
        $this->register($last + 1, $formDir);
        QueryUtils::sqlStatementThrowException($insertRow, [$last + 2, self::PID, self::ENCOUNTER]);

        $this->assertGreaterThan($last + 2, $ids->next());
    }

    #[Test]
    public function aNewCarePlanFormSkipsIdsInUse(): void
    {
        $last = EncounterFormIds::CarePlan->next();
        $this->register($last + 1, 'care_plan');

        $this->assertGreaterThan($last + 1, (new CarePlanFormService(new FormService()))->getNextFormId());
    }

    #[Test]
    public function anImportedCarePlanSkipsTheIdOfAFormWithoutRows(): void
    {
        $empty = $this->registerAfterLargest(
            'SELECT COALESCE(MAX(id), 0) AS largest FROM form_care_plan',
            'care_plan',
        );

        (new CdaTemplateImportDispose())->InsertCarePlan([[
            'date' => '2026-02-01',
            'end_date' => '',
            'reason_date_low' => '',
            'reason_date_high' => '',
            'code' => 'SNOMED-CT:735985000',
            'text' => 'Fixture plan',
            'description' => 'Fixture plan',
            'plan_type' => 'plan_of_care',
        ]], self::PID, $this->createStub(CarecoordinationTable::class));

        $imported = QueryUtils::fetchSingleValue('SELECT id FROM form_care_plan WHERE pid = ?', 'id', [self::PID]);
        $this->assertNotSame($empty, $this->positiveId($imported));
    }

    #[Test]
    public function anImportedFunctionalStatusSkipsTheIdOfAFormWithoutRows(): void
    {
        $empty = $this->registerAfterLargest(
            'SELECT COALESCE(MAX(id), 0) AS largest FROM form_functional_cognitive_status',
            'functional_cognitive_status',
        );

        $status = [['date' => '', 'code' => '105504002', 'text' => 'Fixture status', 'description' => 'Fixture status']];
        $table = $this->createStub(CarecoordinationTable::class);
        $importer = new CdaTemplateImportDispose();
        $importer->InsertFunctionalCognitiveStatus($status, self::PID, $table);
        $importer->InsertFunctionalCognitiveStatusNew($status, self::PID, $table);

        $imported = QueryUtils::fetchTableColumn(
            'SELECT id FROM form_functional_cognitive_status WHERE pid = ?',
            'id',
            [self::PID],
        );
        $ids = array_map($this->positiveId(...), $imported);
        $this->assertCount(2, array_unique($ids), 'each import takes its own id');
        $this->assertNotContains($empty, $ids);
    }

    private function positiveId(mixed $id): int
    {
        $id = EncounterFormAccess::canonicalId($id);
        $this->assertNotNull($id);
        $this->assertGreaterThan(0, $id);
        return $id;
    }

    /**
     * Register a form without rows under the id after the largest one its table holds.
     *
     * @param literal-string $largestSql
     */
    private function registerAfterLargest(string $largestSql, string $formDir): int
    {
        $formId = (EncounterFormAccess::canonicalId(QueryUtils::fetchSingleValue($largestSql, 'largest')) ?? 0) + 1;
        $this->register($formId, $formDir);
        return $formId;
    }

    private function register(int $formId, string $formDir): void
    {
        QueryUtils::sqlInsert(
            'INSERT INTO forms (date, encounter, form_name, form_id, pid, formdir) VALUES (NOW(), ?, ?, ?, ?, ?)',
            [self::ENCOUNTER, 'Fixture form', $formId, self::PID, $formDir],
        );
    }

    private function removeRows(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM forms WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM form_care_plan WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM form_clinical_notes WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM form_functional_cognitive_status WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM form_encounter WHERE pid = ?', [self::PID]);
    }
}
